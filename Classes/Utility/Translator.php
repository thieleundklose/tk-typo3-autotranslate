<?php
declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace ThieleUndKlose\Autotranslate\Utility;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\RelationHandler;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\DataHandling\Localization\State;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\EventDispatcher\EventDispatcherInterface;
use ThieleUndKlose\Autotranslate\Event\AfterTranslateEvent;
use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use ThieleUndKlose\Autotranslate\Service\GlossaryService;
use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;
use ThieleUndKlose\Autotranslate\Service\TranslationCacheService;
use ThieleUndKlose\Autotranslate\Translation\DeepLGlossaryTranslationProvider;
use ThieleUndKlose\Autotranslate\Translation\DeepLTranslationProvider;
use ThieleUndKlose\Autotranslate\Translation\GlossaryTranslationProviderInterface;
use ThieleUndKlose\Autotranslate\Translation\GlossaryMode;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderFactory;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;
use ThieleUndKlose\Autotranslate\ValueObject\TranslationResult;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\RequestFactory;

class Translator implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    const AUTOTRANSLATE_LAST = 'autotranslate_last';
    const AUTOTRANSLATE_EXCLUDE = 'autotranslate_exclude';
    const AUTOTRANSLATE_LANGUAGES = 'autotranslate_languages';

    const TRANSLATE_MODE_BOTH = 'create_update';
    const TRANSLATE_MODE_UPDATE_ONLY = 'update_only';
    const TRANSLATE_MODE_CREATE_ONLY = 'create_only';

    private static ?TranslationRun $translationRun = null;

    public static function withTranslationRun(callable $operation, ?TranslationRun $run = null)
    {
        $previous = self::$translationRun;
        self::$translationRun = $run ?? $previous ?? new TranslationRun();
        try {
            return $operation();
        } finally {
            self::$translationRun = $previous;
        }
    }

    public $languages = [];
    public $siteLanguages = [];
    protected $apiKey = null;
    protected $pageId = null;
    protected $glossaryService = null;
    private EventDispatcherInterface $eventDispatcher;

    /** Provider status cached on the first request for uncached texts. */
    private ?array $providerStatus = null;
    private bool $providerValidated = false;

    private int $translatedFieldCount = 0;

    private ?TranslationResult $lastTranslationResult = null;

    /**
     * object constructor
     *
     * @param int $pageId
     * @return void
     */
    function __construct(int $pageId, ?EventDispatcherInterface $eventDispatcher = null) {
        $this->pageId = $pageId;
        list('key' => $this->apiKey) = TranslationHelper::apiKey($this->pageId);
        $this->siteLanguages = TranslationHelper::siteConfigurationValue($this->pageId, ['languages']);
        $this->glossaryService = GeneralUtility::makeInstance(GlossaryService::class);
        $this->eventDispatcher = $eventDispatcher ?? GeneralUtility::makeInstance(EventDispatcherInterface::class);
    }

    /**
     * Translate the loaded record to target languages
     *
     * @param string $table
     * @param int $recordUid
     * @param DataHandler|null $parentObject
     * @param string|null $languagesToTranslate
     * @param string $translateMode
     * @param string[]|null $changedFields Datamap fields for the current save; null keeps full translation.
     * @return void
     * @throws \Throwable If translation cannot be processed outside an individual target-language operation.
     */
    public function translate(
        string $table,
        int $recordUid,
        ?DataHandler $parentObject = null,
        ?string $languagesToTranslate = null,
        string $translateMode = self::TRANSLATE_MODE_BOTH,
        ?array $changedFields = null
    ): void {
        $this->lastTranslationResult = self::withTranslationRun(function () use ($table, $recordUid, $parentObject, $languagesToTranslate, $translateMode, $changedFields) {
            return $this->performTranslation(
                $table,
                $recordUid,
                $parentObject,
                $languagesToTranslate,
                $translateMode,
                $changedFields
            );
        });
    }

    /**
     * Translate the loaded record and report the number of translated fields.
     *
     * Batch processing uses this method to distinguish successful translations
     * from records that were skipped or produced no translation result.
     *
     * @param string[]|null $changedFields
     * @return TranslationResult
     * @throws \Throwable If target configuration, localization or translation fails.
     */
    public function translateWithResult(
        string $table,
        int $recordUid,
        ?DataHandler $parentObject = null,
        ?string $languagesToTranslate = null,
        string $translateMode = self::TRANSLATE_MODE_BOTH,
        ?array $changedFields = null
    ): TranslationResult {
        $this->lastTranslationResult = null;
        $this->translate(
            $table,
            $recordUid,
            $parentObject,
            $languagesToTranslate,
            $translateMode,
            $changedFields
        );

        if ($this->lastTranslationResult === null) {
            // A legacy XCLASS may override translate() without knowing about
            // structured results. It was invoked, so retain its former success
            // semantics instead of silently bypassing the override.
            $result = new TranslationResult();
            $result->markAsAssumedSuccessful();
            return $result;
        }

        return $this->lastTranslationResult;
    }

    /**
     * Standard result-aware translation implementation.
     */
    protected function performTranslation(
        string $table,
        int $recordUid,
        ?DataHandler $parentObject = null,
        ?string $languagesToTranslate = null,
        string $translateMode = self::TRANSLATE_MODE_BOTH,
        ?array $changedFields = null
    ): TranslationResult {

        $record = Records::getRecord($table, $recordUid);

        // exit if record does not exist (e.g. deleted between query and access)
        if ($record === null) {
            LogUtility::log($this->logger, 'Record {table}:{uid} not found, skipping translation.', [
                'table' => $table,
                'uid' => $recordUid,
            ], LogUtility::MESSAGE_WARNING);
            return TranslationResult::skipped(sprintf('Record %s:%d no longer exists.', $table, $recordUid));
        }

        // exit if record is localized one
        $parentField = TranslationHelper::translationOrigPointerField($table);
        if ($parentField === null || $record[$parentField] > 0) {
            return TranslationResult::skipped(sprintf('Record %s:%d is not a translatable source record.', $table, $recordUid));
        }

        // exit if record is marked for exclude
        if (self::isExcluded($table, $record)) {
            return TranslationResult::skipped(sprintf('Record %s:%d is excluded from automatic translation.', $table, $recordUid));
        }

        // load translation columns for table
        $columns = TranslationHelper::translationTextfields($this->pageId, $table);
        if ($columns === null) {
            return TranslationResult::skipped(sprintf('No translatable fields are configured for table %s.', $table));
        }

        // set target languages by record if null is given
        if (is_null($languagesToTranslate)) {
            $languagesToTranslate = $record[self::AUTOTRANSLATE_LANGUAGES] ?? '';
        }

        $translationResult = new TranslationResult();
        $localizedContents = [];
        // loop over all target languages
        $languageIds = GeneralUtility::trimExplode(',', $languagesToTranslate, true);
        if ($languageIds === []) {
            return TranslationResult::skipped('No target language was selected for translation.');
        }
        $createOnly = $translateMode === self::TRANSLATE_MODE_CREATE_ONLY;

        // Batch and manual full translations do not pass through the source-page DataHandler hook.
        if (
            !$createOnly
            && $table === 'pages'
            && $changedFields === null
            && (bool)TranslationHelper::siteConfigurationValue($this->pageId, ['autotranslatePagesUpdateSlug'])
            && SlugUtility::usesTranslatedFields(
                SlugUtility::slugFields('pages') ?? [],
                array_intersect_key($record, array_flip($columns))
            )
        ) {
            $slug = SlugUtility::generateSlug($record, 'pages', 'slug');
            if ($slug !== null) {
                SlugUtility::updatePageSlug($recordUid, $slug);
            }
        }

        foreach ($languageIds as $languageId) {
            $localizedContents[$languageId] = [];

            // Skip translation if language matches original record
            if ((int)$languageId === $record['sys_language_uid']) {
                $translationResult->addSkippedReason(sprintf('Language %d is already the source language.', (int)$languageId));
                continue;
            }

            try {
                $existingTranslation = Records::getRecordTranslation($table, $recordUid, (int)$languageId);
                if ($createOnly && $existingTranslation !== null) {
                    $translationResult->addSkippedReason('An existing target-language record was kept in create-only mode.');
                    continue;
                }
                $existedBefore = self::$translationRun->existed($table, $recordUid, (int)$languageId, (bool)$existingTranslation);
                $mainRecordColumns = $existedBefore
                    ? TranslationHelper::filterChangedTranslatableColumns($columns, $changedFields)
                    : $columns;
                $referenceChangedFields = $existedBefore && !$createOnly ? $changedFields : null;
                $mainRecordColumns = self::$translationRun->pending($table, $recordUid, (int)$languageId, $mainRecordColumns);

                if ($translateMode === self::TRANSLATE_MODE_UPDATE_ONLY && !$existingTranslation) {
                    LogUtility::log($this->logger, 'No Translation of {table} with uid {uid} because mode "update only".', [
                        'table' => $table,
                        'uid' => $recordUid
                    ]);
                    $translationResult->addSkippedReason('No existing target-language record was found in update-only mode.');
                    continue;
                }

                $deeplTargetLanguage = $this->deeplTargetLanguage((int)$languageId);
                if ($deeplTargetLanguage === null || trim($deeplTargetLanguage) === '') {
                    throw new \RuntimeException(sprintf(
                        'No translation target language is configured for site language %d.',
                        (int)$languageId
                    ));
                }

                $translatedFieldsBefore = $this->translatedFieldCount;
                if (self::$translationRun->pending($table, $recordUid, (int)$languageId, $columns) !== $columns) {
                    // The same record may already have been translated through its parent.
                    $translationResult->markAsAssumedSuccessful();
                }

                $preparedRecord = null;
                $preparedReferences = null;
                $createdReferences = null;
                if ($createOnly) {
                    // Finish provider requests before TYPO3 creates any target records. A failed request can then be retried.
                    $preparedRecord = $this->prepareCreateOnlyRecord($record, (int)$languageId, $mainRecordColumns, $table);
                    $preparedReferences = [];
                    $this->translateAdditionalReferences(
                        $table,
                        $recordUid,
                        null,
                        (int)$languageId,
                        $parentObject,
                        $translateMode,
                        $referenceChangedFields,
                        [],
                        $preparedReferences
                    );
                } elseif (!$existingTranslation) {
                    $this->checkProviderBeforeLocalization(
                        $table,
                        $recordUid,
                        (int)$languageId,
                        $mainRecordColumns,
                        $parentObject,
                        $translateMode,
                        $referenceChangedFields
                    );
                }

                if (!$existingTranslation) {
                    $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
                    $dataHandler->start([], []);
                    $localizedUid = $dataHandler->localize($table, $recordUid, $languageId);
                    if ($createOnly) {
                        $createdReferences = $dataHandler->copyMappingArray;
                    }
                } else {
                    $localizedUid = $existingTranslation['uid'];
                }

                if ($localizedUid === null || $localizedUid === false) {
                    throw new \RuntimeException(sprintf(
                        'TYPO3 could not create or resolve the target-language record for %s:%d.',
                        $table,
                        $recordUid
                    ));
                }

                $localizedUid = (int)$localizedUid;
                $localizedContents[$languageId][$recordUid] = $localizedUid;
                $this->translateAdditionalReferences(
                    $table,
                    $recordUid,
                    $localizedUid,
                    (int)$languageId,
                    $parentObject,
                    $translateMode,
                    $referenceChangedFields,
                    [],
                    $preparedReferences,
                    $createdReferences
                );

                $this->synchronizeLocalizedRelations(
                    $table,
                    $record,
                    $localizedUid,
                    (int)$languageId,
                    $translateMode
                );

                // Translate properties with given service
                $translatedColumns = $this->translatePreparedRecord($record, (int)$languageId, $mainRecordColumns, $table, $localizedUid, $preparedRecord);

                if (count($translatedColumns) > 0) {
                    Records::updateRecord($table, $localizedUid, $translatedColumns);
                    self::$translationRun->complete($table, $recordUid, (int)$languageId, array_keys($translatedColumns));
                }

                if (!$existingTranslation || (
                    $table === 'pages'
                    && (bool)TranslationHelper::siteConfigurationValue($this->pageId, ['autotranslatePagesUpdateSlug'])
                    && SlugUtility::usesTranslatedFields(SlugUtility::slugFields($table) ?? [], $translatedColumns, $existingTranslation)
                )) {
                    $this->generateSlugs($table, $localizedUid);
                }

                $translatedFieldsForLanguage = $this->translatedFieldCount - $translatedFieldsBefore;
                if ($translatedFieldsForLanguage > 0) {
                    $translationResult->addTranslatedFields($translatedFieldsForLanguage);
                } else {
                    if ($columns === [] && $changedFields === []) {
                        $skippedReason = sprintf(
                            'No record fields were changed and no translatable fields are configured for table %s.',
                            $table
                        );
                    } elseif ($columns === []) {
                        $skippedReason = sprintf('No translatable fields are configured for table %s.', $table);
                    } elseif ($mainRecordColumns === []) {
                        $skippedReason = sprintf('No configured translatable fields were changed for table %s.', $table);
                    } else {
                        $skippedReason = 'No non-empty field values were translated.';
                    }

                    $logType = $columns === []
                        ? LogUtility::MESSAGE_WARNING
                        : LogUtility::MESSAGE_NOTICE;
                    if ($logType === LogUtility::MESSAGE_WARNING) {
                        $translationResult->addWarning($skippedReason);
                    } else {
                        $translationResult->addSkippedReason($skippedReason);
                    }
                    LogUtility::log(
                        $this->logger,
                        'Translation of {table}:{uid} to site language {targetLanguage} was skipped: {reason}',
                        [
                            'table' => $table,
                            'uid' => $recordUid,
                            'targetLanguage' => (int)$languageId,
                            'reason' => $skippedReason,
                        ],
                        $logType
                    );
                }
            } catch (\Exception $e) {
                $messageData = [
                    'table' => $table,
                    'uid' => $recordUid,
                    'targetLanguage' => (int)$languageId,
                    'error' => $e->getMessage(),
                ];
                LogUtility::log(
                    $this->logger,
                    'Translation of {table}:{uid} to site language {targetLanguage} failed: {error}',
                    $messageData,
                    LogUtility::MESSAGE_ERROR
                );
                $translationResult->addError(sprintf(
                    'Site language %d failed: %s',
                    (int)$languageId,
                    $e->getMessage()
                ));
            }
        }

        if ($translationResult->hasTranslations()) {
            Records::updateRecord($table, $recordUid, [
                self::AUTOTRANSLATE_LAST => time()
            ]);
        }

        return $translationResult;
    }

    private function checkProviderBeforeLocalization(
        string $table,
        int $recordUid,
        int $targetLanguageUid,
        array $columns,
        ?DataHandler $parentObject,
        string $translateMode,
        ?array $changedFields,
        array $processedReferences = []
    ): void {
        $siteConfiguration = TranslationHelper::siteConfigurationValue($this->pageId) ?? [];
        $glossaryMode = ManagedGlossaryService::mode($siteConfiguration);
        $hasDeepLSelection = GlossaryMode::allowsSiteGlossaries($siteConfiguration)
            && !TranslationProviderFactory::usesCustomProvider() && $this->deepLGlossaryIds($targetLanguageUid) !== [];
        if ($glossaryMode !== GlossaryMode::NATIVE && !$hasDeepLSelection
            && ($this->providerValidated || TranslationProviderFactory::usesCustomProvider())) {
            return;
        }

        // Legacy overrides can translate independently of the built-in providers.
        if (!$this->usesBuiltInRecordTranslation()) {
            return;
        }

        if ($columns !== []) {
            $record = Records::getRecord($table, $recordUid);
            if (is_array($record) && !self::isExcluded($table, $record)) {
                $this->prepareRecordTranslation($record, $targetLanguageUid, $columns, $table, true);
            }
        }

        $this->translateAdditionalReferences(
            $table,
            $recordUid,
            null,
            $targetLanguageUid,
            $parentObject,
            $translateMode,
            $changedFields,
            $processedReferences
        );
    }

    private function translateAdditionalReferences(
        string $table,
        int $recordUid,
        ?int $localizedUid,
        int $targetLanguageUid,
        ?DataHandler $parentObject,
        string $translateMode,
        ?array $changedFields = null,
        array $processedReferences = [],
        ?array &$preparedReferences = null,
        ?array &$createdReferences = null
    ): void {
        $checkOnly = $localizedUid === null;
        $prepareCreateOnly = $checkOnly && $preparedReferences !== null;
        if ($checkOnly && !$prepareCreateOnly && $this->providerValidated) {
            return;
        }

        $processedKey = $table . ':' . $recordUid . ':' . $targetLanguageUid;
        if (isset($processedReferences[$processedKey])) {
            return;
        }
        $processedReferences[$processedKey] = true;

        foreach (TranslationHelper::additionalReferenceTables() as $referenceTable) {
            $columnsReference = TranslationHelper::translationTextfields($this->pageId, $referenceTable);
            $autotranslateReferences = TranslationHelper::translationReferenceColumns($this->pageId, $table, $referenceTable);

            if (empty($autotranslateReferences)) {
                continue;
            }

            foreach ($autotranslateReferences as $referenceColumn) {
                $foreignField = $this->getForeignFieldForReferenceColumn($table, $referenceColumn, $referenceTable);
                if ($foreignField === null) {
                    continue;
                }

                $config = $GLOBALS['TCA'][$table]['columns'][$referenceColumn]['config'];
                $localizedRelation = [];
                $synchronizeFileVisibility = false;
                if (!$checkOnly) {
                    $localizedRelation = $config['type'] === 'inline'
                        ? TranslationHelper::inlineRelationFields($config, $table, $localizedUid)
                        : [$foreignField => $localizedUid];
                    if ($referenceTable === 'sys_file_reference') {
                        $storedState = json_decode((string)Records::getRecord($table, $localizedUid, 'l10n_state'), true);
                        $localizationState = State::create($table);
                        if ($localizationState !== null && is_array($storedState)) {
                            $localizationState->update($storedState);
                        }
                        $synchronizeFileVisibility = $localizationState !== null && $localizationState->isParentState($referenceColumn);
                    }
                }

                foreach ($this->getReferenceUidsForTranslation($table, $recordUid, $referenceTable, $referenceColumn) as $referenceUid) {
                    $referenceUid = (int)$referenceUid;
                    if (!$this->shouldProcessReferenceColumn($changedFields, $referenceColumn, $referenceTable, $referenceUid, $parentObject)) {
                        continue;
                    }

                    $referenceTranslation = Records::getRecordTranslation($referenceTable, $referenceUid, $targetLanguageUid);
                    if (!$checkOnly && $referenceTranslation === null) {
                        $referenceTranslation = $this->findLocalizedInlineReferenceRecord(
                            $referenceTable,
                            $referenceUid,
                            $targetLanguageUid,
                            $localizedRelation
                        );
                    }
                    $preparedReference = null;
                    if ($preparedReferences !== null) {
                        $isPrepared = array_key_exists($referenceUid, $preparedReferences[$referenceTable] ?? []);
                        if ($prepareCreateOnly) {
                            if ($referenceTranslation !== null || $isPrepared) {
                                continue;
                            }
                            $preparedReferences[$referenceTable][$referenceUid] = null;
                        } else {
                            // TYPO3 can create children during parent localization. Only apply the plan to those copies
                            // or to records that still need to be localized.
                            if (!$isPrepared || ($referenceTranslation !== null
                                && (int)$referenceTranslation['uid'] !== (int)($createdReferences[$referenceTable][$referenceUid] ?? 0))) {
                                continue;
                            }
                            $preparedReference = $preparedReferences[$referenceTable][$referenceUid];
                            unset($preparedReferences[$referenceTable][$referenceUid]);
                        }
                    }
                    $referenceChangedFields = $preparedReferences !== null ? null : self::$translationRun->changedFields(
                        $referenceTable,
                        $referenceUid,
                        $targetLanguageUid,
                        $referenceTranslation !== null,
                        $parentObject !== null && $changedFields !== null ? [] : null
                    );
                    $changedColumns = TranslationHelper::filterChangedTranslatableColumns($columnsReference ?? [], $referenceChangedFields);
                    $pendingColumns = self::$translationRun->pending($referenceTable, $referenceUid, $targetLanguageUid, $changedColumns);

                    $translatedReferenceUid = $checkOnly ? null : $this->ensureLocalizedInlineReferenceRecord(
                        $referenceTable,
                        $referenceUid,
                        $targetLanguageUid,
                        $localizedRelation,
                        $translateMode,
                        $table,
                        $recordUid,
                        $synchronizeFileVisibility,
                        $referenceTranslation,
                        function () use (
                            $referenceTable,
                            $referenceUid,
                            $targetLanguageUid,
                            $pendingColumns,
                            $parentObject,
                            $translateMode,
                            $referenceChangedFields,
                            $processedReferences
                        ): void {
                            if ($translateMode === self::TRANSLATE_MODE_CREATE_ONLY) {
                                return;
                            }
                            $this->checkProviderBeforeLocalization(
                                $referenceTable,
                                $referenceUid,
                                $targetLanguageUid,
                                $pendingColumns,
                                $parentObject,
                                $translateMode,
                                $referenceChangedFields,
                                $processedReferences
                            );
                        },
                        $createdReferences
                    );

                    if (!$checkOnly && $translatedReferenceUid === null) {
                        continue;
                    }

                    if (!empty($columnsReference)) {
                        $recordReference = $this->getReferenceRecordForTranslation($referenceTable, $referenceUid);
                        if (is_array($recordReference) && !self::isExcluded($referenceTable, $recordReference)) {
                            if ($prepareCreateOnly) {
                                $preparedReferences[$referenceTable][$referenceUid] = $this->prepareCreateOnlyRecord(
                                    $recordReference,
                                    $targetLanguageUid,
                                    $pendingColumns,
                                    $referenceTable
                                );
                            } elseif ($checkOnly) {
                                $this->prepareRecordTranslation($recordReference, $targetLanguageUid, $pendingColumns, $referenceTable, true);
                                if ($this->providerValidated) {
                                    return;
                                }
                            } else {
                                $translatedColumns = $this->translatePreparedRecord(
                                    $recordReference,
                                    $targetLanguageUid,
                                    $pendingColumns,
                                    $referenceTable,
                                    $translatedReferenceUid,
                                    $preparedReference
                                );
                                // Preserve unchanged target text even when the field is also configured for copying.
                                $protectedColumns = array_flip(array_diff($columnsReference, $changedColumns));
                                if ($referenceChangedFields !== null && array_intersect_key($translatedColumns, $protectedColumns) !== []) {
                                    $translatedColumns = array_diff_key($translatedColumns, $protectedColumns, ['l10n_state' => true]);
                                    if ($translatedColumns !== []) {
                                        $l10nState = $this->buildL10nState($referenceTable, array_keys($translatedColumns), $translatedReferenceUid);
                                        if ($l10nState !== null) {
                                            $translatedColumns['l10n_state'] = $l10nState;
                                        }
                                    }
                                }
                                if (count($translatedColumns)) {
                                    Records::updateRecord($referenceTable, $translatedReferenceUid, $translatedColumns);
                                    self::$translationRun->complete($referenceTable, $referenceUid, $targetLanguageUid, array_keys($translatedColumns));
                                }
                            }
                        }
                    }

                    $this->translateAdditionalReferences(
                        $referenceTable,
                        $referenceUid,
                        $translatedReferenceUid,
                        $targetLanguageUid,
                        $parentObject,
                        $translateMode,
                        $referenceChangedFields,
                        $processedReferences,
                        $preparedReferences,
                        $createdReferences
                    );
                    if ($checkOnly && !$prepareCreateOnly && $this->providerValidated) {
                        return;
                    }
                }
            }
        }
    }

    private function getReferenceRecordForTranslation(string $referenceTable, int $referenceUid): ?array
    {
        $record = Records::getRecord($referenceTable, $referenceUid);
        return is_array($record) ? $record : null;
    }

    private static function isExcluded(string $table, array $record): bool
    {
        return in_array($table, TranslationHelper::tablesToTranslate(), true)
            && (int)($record[self::AUTOTRANSLATE_EXCLUDE] ?? 0) === 1;
    }

    private function shouldProcessReferenceColumn(
        ?array $changedFields,
        string $referenceColumn,
        string $referenceTable,
        int $referenceUid,
        ?DataHandler $parentObject
    ): bool {
        if ($changedFields === null) {
            return true;
        }

        if (in_array($referenceColumn, $changedFields, true)) {
            return true;
        }

        if ($parentObject === null) {
            return false;
        }

        if (isset($parentObject->datamap[$referenceTable][$referenceUid])) {
            return true;
        }

        foreach ($parentObject->substNEWwithIDs as $newId => $uid) {
            if ((int)$uid === $referenceUid && isset($parentObject->datamap[$referenceTable][$newId])) {
                return true;
            }
        }

        return false;
    }

    private function synchronizeLocalizedRelations(
        string $table,
        array $record,
        int $localizedUid,
        int $targetLanguageUid,
        string $translateMode
    ): void {
        $ctrl = $GLOBALS['TCA'][$table]['ctrl'] ?? [];
        $translationMetadataColumns = array_filter([
            $ctrl['languageField'] ?? 'sys_language_uid',
            $ctrl['transOrigPointerField'] ?? null,
            $ctrl['transOrigDiffSourceField'] ?? null,
            'l10n_state',
        ]);

        foreach (($GLOBALS['TCA'][$table]['columns'] ?? []) as $columnName => $columnConfiguration) {
            if (in_array($columnName, $translationMetadataColumns, true)) {
                continue;
            }

            $config = $columnConfiguration['config'] ?? [];
            $type = $config['type'] ?? null;

            if (!in_array($type, ['select', 'group', 'category'], true)) {
                continue;
            }

            $referenceTable = $this->resolveReferenceTableForColumn($config);
            if ($referenceTable === null || !isset($GLOBALS['TCA'][$referenceTable]['ctrl']['transOrigPointerField'])) {
                continue;
            }

            $relatedSourceUids = $this->getRelatedRecordUids($table, $record, $columnName, $config, $referenceTable);
            $translatedRelationUids = [];
            foreach ($relatedSourceUids as $relatedSourceUid) {
                $translatedRelationUid = $this->ensureLocalizedReferenceRecord(
                    $referenceTable,
                    $relatedSourceUid,
                    $targetLanguageUid,
                    $translateMode
                );

                if ($translatedRelationUid !== null) {
                    $translatedRelationUids[] = $translatedRelationUid;
                }
            }

            $this->updateRelationField($table, $localizedUid, $columnName, $config, $translatedRelationUids);
        }
    }

    private function resolveReferenceTableForColumn(array $config): ?string
    {
        if (($config['type'] ?? null) === 'category') {
            return 'sys_category';
        }

        return $config['foreign_table'] ?? null;
    }

    private function getRelatedRecordUids(
        string $table,
        array $record,
        string $columnName,
        array $config,
        string $referenceTable
    ): array {
        if (!empty($config['MM'])) {
            return $this->getRelatedMmRecordUids((int)$record['uid'], $config, $referenceTable);
        }

        $relationHandler = GeneralUtility::makeInstance(RelationHandler::class);
        $relationHandler->start(
            (string)($record[$columnName] ?? ''),
            $config['allowed'] ?? $referenceTable,
            $config['MM'] ?? '',
            (int)$record['uid'],
            $table,
            $config
        );

        $relatedUids = array_values(array_unique(array_map(
            'intval',
            $relationHandler->tableArray[$referenceTable] ?? []
        )));

        return array_values(array_filter($relatedUids, static function (int $relatedUid) use ($referenceTable): bool {
            if ($relatedUid <= 0) {
                return false;
            }

            return is_array(Records::getRecord($referenceTable, $relatedUid));
        }));
    }

    private function getRelatedMmRecordUids(int $recordUid, array $config, string $referenceTable): array
    {
        $mmTable = (string)$config['MM'];
        $columnMap = $this->resolveMmColumns($config);
        $sortingColumn = !empty($config['MM_opposite_field']) ? 'sorting_foreign' : 'sorting';
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($mmTable);

        $queryBuilder
            ->select($columnMap['foreign'])
            ->from($mmTable)
            ->where(
                $queryBuilder->expr()->eq(
                    $columnMap['local'],
                    $queryBuilder->createNamedParameter($recordUid, Connection::PARAM_INT)
                )
            )
            ->orderBy($sortingColumn, 'ASC');

        foreach (($config['MM_match_fields'] ?? []) as $field => $value) {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->eq(
                    $field,
                    $queryBuilder->createNamedParameter((string)$value)
                )
            );
        }

        $relatedUids = $queryBuilder->executeQuery()->fetchFirstColumn();
        $relatedUids = array_values(array_unique(array_map('intval', $relatedUids)));

        return array_values(array_filter($relatedUids, static function (int $relatedUid) use ($referenceTable): bool {
            if ($relatedUid <= 0) {
                return false;
            }

            return is_array(Records::getRecord($referenceTable, $relatedUid));
        }));
    }

    private function ensureLocalizedReferenceRecord(
        string $referenceTable,
        int $referenceUid,
        int $targetLanguageUid,
        string $translateMode
    ): ?int {
        $referenceTranslation = Records::getRecordTranslation($referenceTable, $referenceUid, $targetLanguageUid);

        if (!empty($referenceTranslation)) {
            return (int)$referenceTranslation['uid'];
        }

        return null;
    }

    private function ensureLocalizedInlineReferenceRecord(
        string $referenceTable,
        int $referenceUid,
        int $targetLanguageUid,
        array $localizedRelation,
        string $translateMode,
        string $parentTable,
        int $parentUid,
        bool $synchronizeFileVisibility,
        ?array $referenceTranslation,
        callable $beforeLocalization,
        ?array &$createdReferences = null
    ): ?int {
        $isNewLocalization = empty($referenceTranslation);

        if ($translateMode === self::TRANSLATE_MODE_UPDATE_ONLY && empty($referenceTranslation)) {
            LogUtility::log($this->logger, 'No {referenceTable} {referenceUid} Translation of {table} with uid {uid} because mode "update only".', [
                'referenceTable' => $referenceTable,
                'table' => $parentTable,
                'uid' => $parentUid,
                'referenceUid' => $referenceUid,
            ]);
            return null;
        }

        if (empty($referenceTranslation)) {
            $beforeLocalization();
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->start([], []);
            $translatedReferenceUid = $dataHandler->localize($referenceTable, $referenceUid, $targetLanguageUid);
            if ($createdReferences !== null) {
                $createdReferences = array_replace_recursive($createdReferences, $dataHandler->copyMappingArray);
            }

            if ($translateMode !== self::TRANSLATE_MODE_CREATE_ONLY && ($translatedReferenceUid === false || $translatedReferenceUid === null)) {
                $referenceTranslation = Records::getRecordTranslation($referenceTable, $referenceUid, $targetLanguageUid);
                if (empty($referenceTranslation)) {
                    $referenceTranslation = $this->findLocalizedInlineReferenceRecord(
                        $referenceTable,
                        $referenceUid,
                        $targetLanguageUid,
                        $localizedRelation
                    );
                }
                if (!empty($referenceTranslation)) {
                    $translatedReferenceUid = (int)$referenceTranslation['uid'];
                }
            }

            if ($translatedReferenceUid === false || $translatedReferenceUid === null) {
                LogUtility::log($this->logger, 'No {referenceTable} {referenceUid} Translation of {table} with uid {uid} because DataHandler localize failed.', [
                    'referenceTable' => $referenceTable,
                    'table' => $parentTable,
                    'uid' => $parentUid,
                    'referenceUid' => $referenceUid,
                    'languageUid' => $targetLanguageUid,
                ], LogUtility::MESSAGE_WARNING);
                return null;
            }
        } else {
            $translatedReferenceUid = (int)$referenceTranslation['uid'];
        }

        Records::updateRecord(
            $referenceTable,
            (int)$translatedReferenceUid,
            $this->buildInlineReferenceLocalizationUpdateFields(
                $referenceTable,
                $referenceUid,
                $localizedRelation,
                $referenceTable === 'sys_file_reference' ? $synchronizeFileVisibility : $isNewLocalization
            )
        );

        return (int)$translatedReferenceUid;
    }

    private function findLocalizedInlineReferenceRecord(
        string $referenceTable,
        int $referenceUid,
        int $targetLanguageUid,
        array $localizedRelation
    ): ?array {
        $sourceRecord = Records::getRecord($referenceTable, $referenceUid);
        if (!is_array($sourceRecord)) {
            return null;
        }

        $columns = $GLOBALS['TCA'][$referenceTable]['columns'] ?? [];
        $constraints = ['sys_language_uid' => $targetLanguageUid] + $localizedRelation;

        $ctrl = $GLOBALS['TCA'][$referenceTable]['ctrl'] ?? [];
        $parentField = $ctrl['transOrigPointerField'] ?? null;
        if ($parentField !== null) {
            $constraints[$parentField] = $referenceUid;
        }

        if (isset($columns['deleted'])) {
            $constraints['deleted'] = 0;
        }
        if (!isset($constraints['parenttable']) && isset($columns['parenttable'], $sourceRecord['parenttable'])) {
            $constraints['parenttable'] = $sourceRecord['parenttable'];
        }
        if (!isset($constraints['sorting']) && isset($columns['sorting'], $sourceRecord['sorting'])) {
            $constraints['sorting'] = $sourceRecord['sorting'];
        }

        $orderBy = [];
        if (isset($columns['sorting'])) {
            $orderBy['sorting'] = 'ASC';
        }
        $orderBy['uid'] = 'ASC';

        return Records::getFirstRecordByFields($referenceTable, $constraints, $orderBy);
    }

    private function buildInlineReferenceLocalizationUpdateFields(
        string $referenceTable,
        int $referenceUid,
        array $localizedRelation,
        bool $synchronizeVisibility
    ): array {
        $fields = $localizedRelation;

        $ctrl = $GLOBALS['TCA'][$referenceTable]['ctrl'] ?? [];
        $parentField = $ctrl['transOrigPointerField'] ?? null;
        if ($parentField !== null) {
            $fields[$parentField] = $referenceUid;
        }

        $translationSourceField = $ctrl['translationSource'] ?? null;
        if ($translationSourceField !== null) {
            $fields[$translationSourceField] = $referenceUid;
        }

        // Keep the existing visibility if the source record has meanwhile disappeared.
        $disabledField = $ctrl['enablecolumns']['disabled'] ?? 'hidden';
        if ($synchronizeVisibility && !isset($fields[$disabledField]) && isset($GLOBALS['TCA'][$referenceTable]['columns'][$disabledField])) {
            $disabledValue = Records::getRecord($referenceTable, $referenceUid, $disabledField);
            if ($disabledValue !== null) {
                $fields[$disabledField] = (int)$disabledValue;
            }
        }

        return $fields;
    }

    private function isTranslationCreationAllowedForTable(string $table): bool
    {
        $siteConfiguration = TranslationHelper::siteConfigurationValue($this->pageId);
        if (!is_array($siteConfiguration)) {
            return true;
        }

        $enabledField = TranslationHelper::configurationFieldname($table, 'enabled');
        if (!array_key_exists($enabledField, $siteConfiguration)) {
            return true;
        }

        return (bool)$siteConfiguration[$enabledField];
    }

    private function updateRelationField(
        string $table,
        int $localizedUid,
        string $columnName,
        array $config,
        array $translatedRelationUids
    ): void {
        $translatedRelationUids = array_values(array_unique(array_filter(array_map('intval', $translatedRelationUids))));
        $fieldValue = in_array(($config['renderType'] ?? ''), ['selectSingle', 'selectTree'], true)
            ? (string)($translatedRelationUids[0] ?? 0)
            : implode(',', $translatedRelationUids);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([
            $table => [
                $localizedUid => [
                    $columnName => $fieldValue,
                ],
            ],
        ], []);
        $dataHandler->process_datamap();
    }

    private function resolveMmColumns(array $config): array
    {
        if (!empty($config['MM_opposite_field'])) {
            return [
                'local' => 'uid_foreign',
                'foreign' => 'uid_local',
            ];
        }

        return [
            'local' => 'uid_local',
            'foreign' => 'uid_foreign',
        ];
    }

    /**
     * Prepare text values before applying translated record fields or dispatching events.
     */
    private function prepareRecordTranslation(
        array $record,
        int $targetLanguageUid,
        array $columns,
        string $table,
        bool $checkOnly = false
    ): array {
        $translatedColumns = [];
        $translatedFields = [];

        $toTranslateObject = array_intersect_key($record, array_flip($columns));
        $toTranslate = array_filter(
            $toTranslateObject,
            fn($value, $field) => $this->isSupportedTextTranslationValue($table, (string)$field, $value),
            ARRAY_FILTER_USE_BOTH
        );
        $deeplSourceLang = $this->deeplSourceLanguage();
        $deeplTargetLang = $this->deeplTargetLanguage($targetLanguageUid);
        if ($deeplTargetLang !== null) {
            foreach ($toTranslateObject as $field => $value) {
                if ($value === null && $this->inheritsFileMetadata($table, (string)$field)) {
                    continue;
                }

                if ($this->isEmptySupportedTextTranslationValue($table, (string)$field, $value)) {
                    $translatedColumns[$field] = '';
                }
            }
        }

        $result = null;
        $glossaryId = null;
        if (count($toTranslate) > 0 && $deeplTargetLang !== null) {
            $provider = TranslationProviderFactory::create($this->apiKey);

            $siteConfiguration = TranslationHelper::siteConfigurationValue($this->pageId) ?? [];
            $glossaryMode = ManagedGlossaryService::mode($siteConfiguration);
            $glossaryPageId = $table === 'pages' ? (int)$record['uid'] : (int)$this->pageId;
            $selectedIds = $provider instanceof DeepLTranslationProvider && GlossaryMode::allowsSiteGlossaries($siteConfiguration)
                ? $this->deepLGlossaryIds($targetLanguageUid) : [];
            if ($glossaryMode === GlossaryMode::WEBVISION && $provider instanceof GlossaryTranslationProviderInterface && $deeplSourceLang) {
                $glossary = $this->glossaryService->getGlossaryForProvider($deeplSourceLang, $deeplTargetLang, $this->pageId, $provider);
                $glossaryId = $glossary !== null ? $glossary->glossaryId : null;
            }
            if ($selectedIds !== []) {
                if ($glossaryMode === GlossaryMode::NATIVE) {
                    $terminology = GeneralUtility::makeInstance(ManagedGlossaryService::class)->effectiveTerminology(
                        $glossaryPageId, $targetLanguageUid, $deeplSourceLang, $deeplTargetLang
                    );
                    if ($terminology !== null) {
                        $glossaryId = GeneralUtility::makeInstance(DeepLTerminologyStore::class)->getId((string)$this->apiKey, $terminology);
                    }
                }
                if ($glossaryId !== null) {
                    $selectedIds[] = $glossaryId;
                    $glossaryId = null;
                }
                $provider = $this->scopeDeepLGlossaries($provider, $selectedIds, $deeplSourceLang, $deeplTargetLang);
            } elseif ($glossaryMode === GlossaryMode::NATIVE) {
                $provider = GeneralUtility::makeInstance(ManagedGlossaryService::class)->scopeProvider(
                    $provider, $glossaryPageId, $targetLanguageUid, $deeplSourceLang, $deeplTargetLang
                );
            }

            foreach (array_keys($toTranslate) as $field) {
                if (!$this->isSupportedFlexFormTranslationField($table, (string)$field)) {
                    continue;
                }

                $translatedFlexForm = $this->translateFlexForm(
                    $record,
                    $table,
                    (string)$field,
                    $deeplSourceLang,
                    $deeplTargetLang,
                    $provider,
                    $glossaryId,
                    $checkOnly
                );
                if ($translatedFlexForm !== null) {
                    $translatedColumns[$field] = $translatedFlexForm;
                    $translatedFields[$field] = true;
                }
                unset($toTranslate[$field]);
            }

            $toTranslate = $this->extractAndReplaceTranslatableHtmlAttributes($toTranslate);
            $result = empty($toTranslate) ? [] : $this->translateItems($record, $table, $toTranslate, $deeplSourceLang, $deeplTargetLang, $provider, $glossaryId, null, $checkOnly);
        }

        $keys = array_keys($toTranslate);
        if (!empty($result)) {
            $translatedAttributes = [];
            foreach ($result as $k => $v) {
                // Skip null values to prevent str_replace errors
                if ($v === null) {
                    continue;
                }

                $field = $keys[$k];
                if (strpos($field, '__ATTR__') === 0) {
                    $translatedAttributes[$field] = $v->text;
                }
            }

            foreach ($result as $k => $v) {
                // Skip null values to prevent str_replace errors
                if ($v === null) {
                    continue;
                }

                $field = $keys[$k];
                if (strpos($field, '__ATTR__') === 0) {
                    continue;
                }
                $translatedValue = $this->restoreTranslatedHtmlAttributes($v->text, $translatedAttributes);
                $translatedColumns[$field] = $translatedValue;
                $translatedFields[$field] = true;
            }
        }

        return [$translatedColumns, $translatedFields, $deeplSourceLang, $deeplTargetLang, $toTranslate, $result];
    }

    /**
     * This function translates the given object properties
     *
     * @param array $record
     * @param int $targetLanguageUid
     * @param array $columns
     * @param string $table
     * @param int $localizedUid
     * @return array
     */
    public function translateRecordProperties(array $record, int $targetLanguageUid, array $columns, string $table, int $localizedUid): array
    {
        return $this->applyPreparedRecord(
            $record,
            $targetLanguageUid,
            $table,
            $localizedUid,
            $this->prepareRecordTranslation($record, $targetLanguageUid, $columns, $table)
        );
    }

    private function usesBuiltInRecordTranslation(): bool
    {
        return (new \ReflectionMethod($this, 'translateRecordProperties'))->getDeclaringClass()->getName() === self::class;
    }

    private function prepareCreateOnlyRecord(array $record, int $targetLanguageUid, array $columns, string $table): ?array
    {
        return $this->usesBuiltInRecordTranslation()
            ? $this->prepareRecordTranslation($record, $targetLanguageUid, $columns, $table)
            : null;
    }

    private function translatePreparedRecord(
        array $record,
        int $targetLanguageUid,
        array $columns,
        string $table,
        int $localizedUid,
        ?array $prepared
    ): array {
        return $prepared === null
            ? $this->translateRecordProperties($record, $targetLanguageUid, $columns, $table, $localizedUid)
            : $this->applyPreparedRecord($record, $targetLanguageUid, $table, $localizedUid, $prepared);
    }

    private function applyPreparedRecord(array $record, int $targetLanguageUid, string $table, int $localizedUid, array $prepared): array
    {
        [$translatedColumns, $translatedFields, $deeplSourceLang, $deeplTargetLang, $toTranslate, $result] = $prepared;

        // add fields to copy in translation from extension configuration
        $fieldsToCopy = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('autotranslate', 'fieldsToCopy');
        $fields = $fieldsToCopy ? GeneralUtility::trimExplode(',', $fieldsToCopy, true) : [];
        if ($table === 'sys_file_reference') {
            $disabledField = $GLOBALS['TCA'][$table]['ctrl']['enablecolumns']['disabled'] ?? 'hidden';
            $fields = array_diff($fields, [$disabledField]);
        }
        foreach ($record as $field => $value) {
            if (isset($record[$field]) && !isset($translatedColumns[$field]) && in_array($field, $fields, true)) {
                $translatedColumns[$field] = $value;
            }
        }

        if (!empty($translatedColumns)) {
            $translatedColumns = $this->dispatchAfterTranslateEvent(
                $translatedColumns,
                $record,
                $targetLanguageUid,
                $table,
                $localizedUid,
                $deeplSourceLang,
                $deeplTargetLang
            );
        }

        if (!empty($translatedColumns)) {
            $l10nState = $this->buildL10nState($table, array_keys($translatedColumns), $localizedUid);
            if ($l10nState !== null) {
                $translatedColumns['l10n_state'] = $l10nState;
            }
        }

        $translatedFieldCount = count(array_intersect_key($translatedColumns, $translatedFields));
        if ($translatedFieldCount > 0) {
            // Only stamp records with at least one translated value.
            $translatedColumns[self::AUTOTRANSLATE_LAST] = time();
            $this->translatedFieldCount += $translatedFieldCount;

            LogUtility::log($this->logger, 'Successfully translated {fieldCount} field(s) to target language {deeplTargetLang}.', [
                'fieldCount' => $translatedFieldCount,
                'deeplTargetLang' => $deeplTargetLang,
                'toTranslate' => $toTranslate,
                'result' => $result,
                'translatedColumns' => $translatedColumns,
            ]);
        }

        return $translatedColumns;
    }

    /**
     * Dispatches the PSR-14 post-processing event for translated columns.
     *
     * Listeners receive the translated values before AutoTranslate adds internal
     * bookkeeping fields, so they can safely normalize or replace only real
     * translated record columns.
     */
    private function dispatchAfterTranslateEvent(
        array $translatedColumns,
        array $record,
        int $targetLanguageUid,
        string $table,
        int $localizedUid,
        ?string $deeplSourceLang,
        ?string $deeplTargetLang
    ): array {
        $event = new AfterTranslateEvent(
            $translatedColumns,
            $record,
            $targetLanguageUid,
            $table,
            $localizedUid,
            $deeplSourceLang,
            $deeplTargetLang
        );

        $this->eventDispatcher->dispatch($event);

        return $event->getTranslatedColumns();
    }

    private function isSupportedTextTranslationValue(string $table, string $field, $value): bool
    {
        if (!$this->isSupportedTextTranslationField($table, $field)) {
            return false;
        }

        if ($value === null || $value === '') {
            return false;
        }

        return !is_numeric($value) || !is_scalar($value);
    }

    private function isEmptySupportedTextTranslationValue(string $table, string $field, $value): bool
    {
        return ($value === null || $value === '') && $this->isSupportedTextTranslationField($table, $field);
    }

    private function inheritsFileMetadata(string $table, string $field): bool
    {
        if ($table !== 'sys_file_reference') {
            return false;
        }

        $config = $GLOBALS['TCA'][$table]['columns'][$field]['config'] ?? [];
        // TYPO3 v11 declares nullable fields with eval=null.
        $nullable = $config['nullable'] ?? GeneralUtility::inList($config['eval'] ?? '', 'null');

        return $nullable
            && ($config['mode'] ?? null) === 'useOrOverridePlaceholder'
            && strpos($config['placeholder'] ?? '', '__row|uid_local|metadata|') === 0;
    }

    /**
     * Checks whether the configured field contains a supported text value.
     *
     * Regular TCA text fields are limited to `input` and `text` fields without
     * integer evaluation. TCA `type=flex` columns are accepted here as containers;
     * their individual FlexForm child fields are filtered later from the resolved
     * FlexForm data structure.
     */
    private function isSupportedTextTranslationField(string $table, string $field): bool
    {
        $fieldConfiguration = $GLOBALS['TCA'][$table]['columns'][$field]['config'] ?? [];
        $fieldType = $fieldConfiguration['type'] ?? null;
        if ($this->isSupportedFlexFormTranslationField($table, $field)) {
            return true;
        }

        if (!in_array($fieldType, ['input', 'text'], true)) {
            return false;
        }

        $evalList = GeneralUtility::trimExplode(',', (string)($fieldConfiguration['eval'] ?? ''), true);
        if (in_array('int', $evalList, true)) {
            return false;
        }

        return true;
    }

    /**
     * Checks whether a configured TCA column is a FlexForm container.
     *
     * This intentionally relies on the TCA field type instead of a fixed column
     * name such as `pi_flexform`, so custom FlexForm columns can be translated
     * when they are explicitly listed in the site configuration text fields.
     */
    private function isSupportedFlexFormTranslationField(string $table, string $field): bool
    {
        return ($GLOBALS['TCA'][$table]['columns'][$field]['config']['type'] ?? null) === 'flex';
    }

    /**
     * Builds l10n_state array for translated fields
     *
     * @param string $table
     * @param array $translatedFields
     * @param int $localizedUid
     * @return string|null JSON encoded l10n_state, or null when it must not be updated
     */
    private function buildL10nState(string $table, array $translatedFields, int $localizedUid): ?string
    {
        if (!State::isApplicable($table)) {
            return null;
        }

        try {
            $existingL10nState = Records::getRecord($table, $localizedUid, 'l10n_state');
            if ($existingL10nState !== null && $existingL10nState !== '') {
                $decodedState = json_decode((string)$existingL10nState, true);
                if (!is_array($decodedState)) {
                    throw new \UnexpectedValueException('Existing l10n_state is not a valid JSON object.');
                }
            }

            $state = State::fromJSON(
                $table,
                $existingL10nState === null ? null : (string)$existingL10nState
            );
            if ($state === null) {
                return null;
            }

            $state->update(array_fill_keys($translatedFields, State::STATE_CUSTOM));
            $exportedState = $state->export();

            return is_string($exportedState) ? $exportedState : null;

        } catch (\Throwable $e) {
            LogUtility::log($this->logger, 'Error building l10n_state for {table}:{uid}: {error}', [
                'error' => $e->getMessage(),
                'table' => $table,
                'uid' => $localizedUid,
            ], LogUtility::MESSAGE_ERROR);

            return null;
        }
    }

    private function getReferenceUidsForTranslation(string $table, int $recordUid, string $referenceTable, string $referenceColumn): array
    {
        $config = $GLOBALS['TCA'][$table]['columns'][$referenceColumn]['config'] ?? [];
        $foreignField = $this->getForeignFieldForReferenceColumn($table, $referenceColumn, $referenceTable);
        if ($foreignField === null) {
            return [];
        }

        switch ($config['type'] ?? null) {
            case 'file':
                return Records::getRecords($referenceTable, 'uid', [
                    "{$foreignField} = " . $recordUid,
                    "deleted = 0",
                    "sys_language_uid = 0",
                    "tablenames = '{$table}'",
                    "fieldname = '{$referenceColumn}'",
                ]);
            case 'inline':
                $relationFields = TranslationHelper::inlineRelationFields($config, $table, $recordUid);
                return Records::getRecords($referenceTable, 'uid', ['deleted = 0', 'sys_language_uid = 0'], $relationFields);
        }

        return [];
    }

    private function getForeignFieldForReferenceColumn(string $table, string $referenceColumn, string $referenceTable): ?string
    {
        $config = $GLOBALS['TCA'][$table]['columns'][$referenceColumn]['config'] ?? [];
        $foreignField = $config['foreign_field'] ?? null;
        if (is_string($foreignField) && $foreignField !== '') {
            return $foreignField;
        }

        if (($config['type'] ?? null) === 'file' && $referenceTable === 'sys_file_reference') {
            return 'uid_foreign';
        }

        return null;
    }

    /**
     * Reuse the provider status for subsequent records in this run.
     *
     * @throws \RuntimeException If the provider configuration is invalid or the DeepL quota is exhausted.
     */
    private function ensureProviderIsConfigured(): void
    {
        if ($this->providerValidated) {
            return;
        }

        if ($this->providerStatus === null) {
            $this->providerStatus = TranslationProviderFactory::checkConfiguration($this->apiKey);
        }

        $details = $this->providerStatus;
        if ($details['error']) {
            $message = TranslationProviderFactory::usesCustomProvider()
                ? 'Translation provider is not configured correctly'
                : 'DeepL API Key is not valid';
            LogUtility::log($this->logger, $message . ': {error}', [
                'error' => $details['error']
            ], LogUtility::MESSAGE_ERROR);
            throw new \RuntimeException($message . ': ' . $details['error']);
        }
        if (!empty($details['warning'])) {
            LogUtility::log($this->logger, 'DeepL API warning: {warning}', [
                'warning' => $details['warning']
            ], LogUtility::MESSAGE_WARNING);
        }
        if (!$details['isValid']) {
            LogUtility::log($this->logger, 'DeepL API Key is not valid: {error}', [
                'error' => 'No API Key given.'
            ], LogUtility::MESSAGE_ERROR);
            throw new \RuntimeException('DeepL API Key is not valid: No API Key given.');
        }
        if ($details['charactersLeft'] !== null && $details['charactersLeft'] <= 0) {
            LogUtility::log($this->logger, 'DeepL API Key has no characters left: {charactersLeft}', [
                'charactersLeft' => $details['charactersLeft']
            ], LogUtility::MESSAGE_ERROR);
            throw new \RuntimeException('DeepL API Key has no characters left: ' . $details['charactersLeft']);
        }

        $this->providerValidated = true;
    }

    /**
     * Translates supported child values inside one FlexForm XML column.
     *
     * The resolved FlexForm data structure determines which child fields are
     * sent to the configured provider. Plain `input` and `text` fields use
     * text mode. Richtext-enabled fields use HTML mode.
     *
     * Returns null when the column is empty, invalid, has no supported child
     * fields, or no child value was translated.
     */
    private function translateFlexForm(
        array $record,
        string $table,
        string $columnName,
        ?string $deeplSourceLang,
        string $deeplTargetLang,
        TranslationProviderInterface $provider,
        ?string $glossaryId,
        bool $checkOnly
    ): ?string {
        if (empty($record[$columnName]) || !is_string($record[$columnName])) {
            return null;
        }

        $xml = @simplexml_load_string($record[$columnName]);
        if (!$xml instanceof \SimpleXMLElement) {
            return null;
        }

        $fieldConfigs = $this->flexFormTranslationFieldConfigs($record, $table, $columnName);
        if (empty($fieldConfigs)) {
            return null;
        }

        $hasTranslatedValue = false;
        foreach ($xml->xpath('//field') as $field) {
            $fieldName = trim((string)(((array)$field)['@attributes']['index'] ?? ''));
            if ($fieldName === '' || empty($fieldConfigs[$fieldName])) {
                continue;
            }

            $value = (string)$field->value;
            $isRichtext = (bool)($fieldConfigs[$fieldName]['richtext'] ?? false);
            if (!$this->isSupportedFlexFormTranslationValue($value, $isRichtext)) {
                continue;
            }

            $translationInput = [$fieldName => $value];
            if ($isRichtext) {
                $translationInput = $this->extractAndReplaceTranslatableHtmlAttributes($translationInput);
            }

            $translationResult = $this->translateItems(
                $record,
                $table,
                $translationInput,
                $deeplSourceLang,
                $deeplTargetLang,
                $provider,
                $glossaryId,
                [$fieldName => $isRichtext],
                $checkOnly
            );
            if (!empty($translationResult[0])) {
                $translatedValue = $translationResult[0]->text;
                if ($isRichtext) {
                    $translatedAttributes = [];
                    $translationKeys = array_keys($translationInput);
                    foreach ($translationResult as $resultIndex => $resultItem) {
                        if ($resultItem === null) {
                            continue;
                        }

                        $translationKey = $translationKeys[$resultIndex] ?? '';
                        if (strpos($translationKey, '__ATTR__') === 0) {
                            $translatedAttributes[$translationKey] = $resultItem->text;
                        }
                    }
                    $translatedValue = $this->restoreTranslatedHtmlAttributes($translatedValue, $translatedAttributes);
                }
                $field->value[0] = $translatedValue;
                $hasTranslatedValue = true;
            }
        }

        return $hasTranslatedValue ? $xml->asXML() : null;
    }

    /**
     * Builds translation metadata for supported child fields of a FlexForm column.
     *
     * Supported child field configs are `type=input` and `type=text`. Richtext is
     * detected from `enableRichtext`. Non-text controls, link fields
     * (`renderType=inputLink` or `softref=typolink`) and numeric/date/time fields
     * are deliberately skipped.
     *
     * @return array<string, array{richtext: bool}>
     */
    private function flexFormTranslationFieldConfigs(array $record, string $table, string $columnName): array
    {
        $dataStructure = $this->resolveFlexFormDataStructure($record, $table, $columnName);
        if (!$dataStructure instanceof \SimpleXMLElement) {
            return [];
        }

        $fieldConfigs = [];
        foreach ($dataStructure->xpath('//el/*') as $field) {
            $fieldName = $field->getName();
            $config = $field->config ?? $field->TCEforms->config ?? null;
            if (!$config instanceof \SimpleXMLElement) {
                continue;
            }

            $type = (string)($config->type ?? '');
            if (!in_array($type, ['input', 'text'], true)) {
                continue;
            }

            $renderType = (string)($config->renderType ?? '');
            $softref = (string)($config->softref ?? '');
            if ($renderType === 'inputLink' || strpos($softref, 'typolink') !== false) {
                continue;
            }

            $evalList = GeneralUtility::trimExplode(',', (string)($config->eval ?? ''), true);
            if (array_intersect($evalList, ['int', 'num', 'double2', 'date', 'datetime', 'time'])) {
                continue;
            }

            $fieldConfigs[$fieldName] = [
                'richtext' => !in_array(strtolower(trim((string)($config->enableRichtext ?? ''))), ['', '0', 'false'], true),
            ];
        }

        return $fieldConfigs;
    }

    /**
     * Resolves and parses the FlexForm data structure for a concrete record.
     *
     * Supports inline XML data structures and `FILE:` references. The selected
     * data structure key is resolved from the configured `ds_pointerField`,
     * matching TYPO3's usual exact and wildcard lookup order.
     */
    private function resolveFlexFormDataStructure(array $record, string $table, string $columnName): ?\SimpleXMLElement
    {
        $fieldConfig = $GLOBALS['TCA'][$table]['columns'][$columnName]['config'] ?? [];
        $dataStructures = $fieldConfig['ds'] ?? [];
        if (!is_array($dataStructures)) {
            return null;
        }

        $key = $this->resolveFlexFormDataStructureKey($record, $fieldConfig, $dataStructures);
        if ($key === null || empty($dataStructures[$key]) || !is_string($dataStructures[$key])) {
            return null;
        }

        $dataStructure = $dataStructures[$key];
        if (strpos($dataStructure, 'FILE:') === 0) {
            $fileName = GeneralUtility::getFileAbsFileName(substr($dataStructure, 5));
            if ($fileName === '' || !is_file($fileName)) {
                return null;
            }
            $dataStructure = (string)file_get_contents($fileName);
        }

        $xml = @simplexml_load_string($dataStructure);
        return $xml instanceof \SimpleXMLElement ? $xml : null;
    }

    /**
     * Resolves the FlexForm data structure key for the current record values.
     *
     * Handles both single pointer fields and combined pointer fields such as
     * `list_type,CType`, including TYPO3-style wildcard fallbacks.
     */
    private function resolveFlexFormDataStructureKey(array $record, array $fieldConfig, array $dataStructures): ?string
    {
        $pointerField = $fieldConfig['ds_pointerField'] ?? null;
        if ($pointerField === null) {
            return isset($dataStructures['default']) ? 'default' : null;
        }

        $pointerFields = GeneralUtility::trimExplode(',', (string)$pointerField, true);
        if (count($pointerFields) === 1) {
            $firstValue = (string)($record[$pointerFields[0]] ?? '');
            return $this->firstExistingFlexFormDataStructureKey([$firstValue, 'default'], $dataStructures);
        }

        if (count($pointerFields) === 2) {
            $firstValue = (string)($record[$pointerFields[0]] ?? '');
            $secondValue = (string)($record[$pointerFields[1]] ?? '');
            return $this->firstExistingFlexFormDataStructureKey([
                $firstValue . ',' . $secondValue,
                $firstValue . ',*',
                '*,' . $secondValue,
                $firstValue,
                'default',
            ], $dataStructures);
        }

        return null;
    }

    /**
     * Returns the first candidate key that exists in the configured data structures.
     */
    private function firstExistingFlexFormDataStructureKey(array $candidates, array $dataStructures): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && isset($dataStructures[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Checks whether a FlexForm child value contains translatable content.
     *
     * Empty and numeric scalar values are skipped. HTML-like values are only
     * accepted for richtext-enabled child fields so non-richtext configuration
     * snippets or technical markup are not translated accidentally.
     */
    private function isSupportedFlexFormTranslationValue(string $value, bool $isRichtext): bool
    {
        if (trim($value) === '' || is_numeric($value)) {
            return false;
        }

        return $isRichtext || !$this->isHtml($value);
    }

    /**
     * Translates a batch of text values while preserving the original field order.
     *
     * Richtext fields are translated separately with HTML handling. The
     * optional richtext map is used for virtual FlexForm child field names that
     * do not exist as real TCA columns.
     */
    private function translateItems(
        array $record,
        string $table,
        array $toTranslate,
        ?string $deeplSourceLang,
        string $deeplTargetLang,
        TranslationProviderInterface $provider,
        ?string $glossaryId,
        ?array $richtextMap = null,
        bool $checkOnly = false
    ): array
    {
        $richtextMap = $richtextMap ?? $this->mapRichtextFields($toTranslate, $table, $record);

        $toTranslateText = [];
        $toTranslateHtml = [];

        foreach ($toTranslate as $field => $value) {
            if (!($richtextMap[$field] ?? false)) {
                $toTranslateText[$field] = $value;
            } else {
                $toTranslateHtml[$field] = $value;
            }
        }

        $cacheService = GeneralUtility::makeInstance(TranslationCacheService::class);
        $beforeTranslate = function () use ($checkOnly): bool {
            $this->ensureProviderIsConfigured();
            return !$checkOnly;
        };

        $translatedTextFields = [];
        if (!empty($toTranslateText)) {
            $translatedTextFields = $cacheService->translate(
                $provider,
                array_values($toTranslateText),
                $deeplSourceLang,
                $deeplTargetLang,
                false,
                $glossaryId,
                $checkOnly ? null : $this->logger,
                $beforeTranslate
            );
        }

        $translatedHtmlFields = [];
        if (!empty($toTranslateHtml)) {
            $translatedHtmlFields = $cacheService->translate(
                $provider,
                array_values($toTranslateHtml),
                $deeplSourceLang,
                $deeplTargetLang,
                true,
                $glossaryId,
                $checkOnly ? null : $this->logger,
                $beforeTranslate
            );
        }

        // to bring back order of fields as in $toTranslate
        $mergedResults = [];
        $textIndex = 0;
        $htmlIndex = 0;

        foreach (array_keys($toTranslate) as $field) {
            if (array_key_exists($field, $toTranslateText)) {
                $mergedResults[] = $translatedTextFields[$textIndex] ?? null;
                $textIndex++;
            } elseif (array_key_exists($field, $toTranslateHtml)) {
                $mergedResults[] = $translatedHtmlFields[$htmlIndex] ?? null;
                $htmlIndex++;
            }
        }

        return $mergedResults;
    }

    /**
     * Gibt ein Array zurück, das für jedes Feld aus $toTranslate angibt, ob es ein Richtext-Feld ist.
     *
     * @param array $toTranslate
     * @param string $table
     * @param array $record
     * @return array [ 'fieldname' => bool ]
     */
    public function mapRichtextFields(array $toTranslate, string $table, array $record): array
    {
        $result = [];
        foreach (array_keys($toTranslate) as $columnName) {
            $result[$columnName] = $this->isRichtextField($record, $table, $columnName);
        }
        return $result;
    }

    /**
     * check if the field is a richtext field
     *
     * @param array $record
     * @param string $table
     * @param string $columnName
     * @return boolean
     */
    function isRichtextField(array $record, string $table, string $columnName): bool
    {
        // get tca configuration for the field
        $fieldConfig = $GLOBALS['TCA'][$table]['columns'][$columnName]['config'] ?? null;
        if (!$fieldConfig) {
            return false;
        }

        // check for CType specific configuration
        $ctype = $record['CType'] ?? null;
        if ($ctype && isset($GLOBALS['TCA'][$table]['types'][$ctype]['columnsOverrides'][$columnName]['config'])) {
            $fieldConfig = $GLOBALS['TCA'][$table]['types'][$ctype]['columnsOverrides'][$columnName]['config'];
        }

        // check if the field is a richtext field
        return isset($fieldConfig['enableRichtext']) && $fieldConfig['enableRichtext'];
    }
    /**
     * Replaces placeholders in the HTML with the translated attribute values.
     *
     * @param string $html
     * @param array $attrTranslations [placeholder => translation]
     * @return string
     */
    private function restoreTranslatedHtmlAttributes(string $html, array $attrTranslations): string
    {
        foreach ($attrTranslations as $placeholder => $translatedValue) {
            // Add null check to prevent str_replace errors
            if ($translatedValue !== null) {
                $html = str_replace($placeholder, $translatedValue, $html);
            }
        }
        return $html;
    }

    /**
     * Replaces translatable HTML attributes with placeholders and returns the modified array
     * and the mapping table.
     *
     * @param array $toTranslate
     * @return array [array $modifiedToTranslate, array $attrMap]
     */
    private function extractAndReplaceTranslatableHtmlAttributes(array $toTranslate): array
    {
        $attributeMap = [
            ['tag' => 'a', 'attr' => 'title'],
            // add more attributes as needed
        ];

        $attrMap = [];
        $attrCounter = 1;

        foreach ($toTranslate as $field => &$value) {

            if (!is_string($value) || trim($value) === '' || !$this->isHtml($value)) {
                continue;
            }

            foreach ($attributeMap as $map) {
                $found = $this->extractHtmlAttributes($value, $map['tag'], $map['attr']);
                foreach ($found as $attrValue) {
                    $placeholder = '__ATTR__' . $attrCounter . '__';
                    $attrMap[$placeholder] = $attrValue;
                    $value = $this->replaceHtmlAttributeWithPlaceholder($value, $map['tag'], $map['attr'], $attrValue, $placeholder);
                    $attrCounter++;
                }
            }
        }
        unset($value);

        // Add the attributes as separate entries to translate
        foreach ($attrMap as $placeholder => $original) {
            $toTranslate[$placeholder] = $original;
        }

        return $toTranslate;
    }

    private function isHtml(string $value): bool {
        return $value !== strip_tags($value);
    }

    /**
     * Extrahiert alle Werte eines bestimmten Attributs anhand eines Tag-Namens aus HTML.
     *
     * @param string $html Der HTML-String
     * @param string $tagName Der Tag-Name (z.B. 'a')
     * @param string $attributeName Das Attribut (z.B. 'title')
     * @return array Array mit allen gefundenen Attributwerten
     */
    private function extractHtmlAttributes(string $html, string $tagName, string $attributeName): array
    {
        $values = [];
        if (trim($html) === '') {
            return $values;
        }

        $doc = new \DOMDocument();
        // Fehler unterdrücken, falls ungültiges HTML
        @$doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        $xpath = new \DOMXPath($doc);
        // XPath-Query für alle gewünschten Attribute
        $query = sprintf('//' . $tagName . '[@' . $attributeName . ']');
        foreach ($xpath->query($query) as $node) {
            /** @var \DOMElement $node */
            $values[] = $node->getAttribute($attributeName);
        }
        return $values;
    }

    /**
     * Ersetzt ein bestimmtes Attribut eines Tags in einem HTML-String durch einen Platzhalter.
     *
     * @param string $html Der HTML-String
     * @param string $tag Der Tag-Namen (z.B. 'a')
     * @param string $attr Das Attribut (z.B. 'title')
     * @param string $original Der Originalwert des Attributs, der ersetzt werden soll
     * @param string $placeholder Der Platzhalter, der den Originalwert ersetzen soll
     * @return string Der modifizierte HTML-String
     */
    private function replaceHtmlAttributeWithPlaceholder(string $html, string $tag, string $attr, string $original, string $placeholder): string
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        $xpath = new \DOMXPath($doc);
        $query = sprintf('//' . $tag . '[@' . $attr . ']');
        foreach ($xpath->query($query) as $node) {
            /** @var \DOMElement $node */
            if ($node->getAttribute($attr) === $original) {
                $node->setAttribute($attr, $placeholder);
            }
        }
        // body extrahieren, da loadHTML immer ein vollständiges HTML-Dokument erzeugt
        $body = $doc->getElementsByTagName('body')->item(0);
        $innerHTML = '';
        foreach ($body->childNodes as $child) {
            $innerHTML .= $doc->saveHTML($child);
        }
        return $innerHTML;
    }

    /**
     * @return string|null
     */
    private function deeplSourceLanguage(): ?string
    {
        foreach ($this->siteLanguages as $language) {
            if ((int)$language['languageId'] === 0) {
                if (empty($language['deeplSourceLang'])) {
                    return null;
                }
                return $language['deeplSourceLang'];
            }
        }

        return null;
    }

    /**
     * @param int $languageId
     * @return string|null
     */
    private function deeplTargetLanguage(int $languageId): ?string
    {
        foreach ($this->siteLanguages as $language) {
            if ((int)$language['languageId'] === $languageId) {
                return $language['deeplTargetLang'] ?? null;
            }
        }

        return null;
    }

    private function deepLGlossaryIds(int $languageId): array
    {
        foreach ($this->siteLanguages as $language) {
            if ((int)$language['languageId'] === $languageId) {
                return DeepLTerminologyStore::selectedIds($language[DeepLTerminologyStore::SITE_LANGUAGE_FIELD] ?? null);
            }
        }
        return [];
    }

    private function scopeDeepLGlossaries(
        DeepLTranslationProvider $provider, array $ids, ?string $source, string $target
    ): TranslationProviderInterface {
        $ids = array_unique($ids);
        $limit = DeepLTerminologyStore::MAX_TRANSLATION_GLOSSARIES;
        if (count($ids) > $limit) {
            throw new \RuntimeException(sprintf(
                'DeepL supports up to %d glossaries per translation. This translation would use %d. Reduce the selection in Site Configuration.',
                $limit, count($ids)
            ));
        }
        if ($source === null || trim($source) === '') {
            throw new \RuntimeException('Configure an explicit source language in Site Configuration to use the selected DeepL glossaries.');
        }

        $apiKey = (string)$this->apiKey;
        $store = GeneralUtility::makeInstance(DeepLTerminologyStore::class);
        $revisions = [];
        foreach ($ids as $id) {
            $fetch = static fn (): string => $store->dictionaryRevision($apiKey, $id, $source, $target);
            $revisions[$id] = self::$translationRun === null
                ? $fetch()
                : self::$translationRun->glossaryRevision($apiKey, $id, $source, $target, $fetch);
        }
        return new DeepLGlossaryTranslationProvider($provider, GeneralUtility::makeInstance(RequestFactory::class), $apiKey, $revisions);
    }

    /**
     * Generate Slugs function
     *
     * @param string $table
     * @param integer $uid
     * @return void
     */
    private function generateSlugs(string $table, int $uid): void
    {
        $slugFields = SlugUtility::slugFields($table);
        if (!empty($slugFields)) {
            $record = Records::getRecord($table, $uid);
            $fieldsToUpdate = [];

            foreach (array_keys($slugFields) as $field) {
                $slug = SlugUtility::generateSlug($record, $table, $field, $slugFields);
                if ($slug === null) {
                    continue;
                }
                $fieldsToUpdate[$field] = $slug;
            }

            if (!empty($fieldsToUpdate)) {
                if ($table === 'pages' && isset($fieldsToUpdate['slug'])) {
                    SlugUtility::updatePageSlug($uid, $fieldsToUpdate['slug']);
                    unset($fieldsToUpdate['slug']);
                }
                if ($fieldsToUpdate !== []) {
                    Records::updateRecord($table, $uid, $fieldsToUpdate);
                }
            }
        }
    }
}
