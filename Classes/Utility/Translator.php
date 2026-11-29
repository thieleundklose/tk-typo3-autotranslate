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

use DeepL\TranslateTextOptions;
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
use ThieleUndKlose\Autotranslate\Service\GlossaryService;
use ThieleUndKlose\Autotranslate\Service\TranslationCacheService;
use ThieleUndKlose\Autotranslate\ValueObject\TranslationResult;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use WebVision\Deepltranslate\Glossary\Domain\Dto\Glossary;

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

    /**
     * Cached DeepL checkApiKey() result for this Translator instance.
     * Populated on the first actual DeepL invocation and reused for all
     * subsequent ones so cron runs only hit the usage endpoint once.
     */
    private ?array $deeplApiKeyDetails = null;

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
     * from records that were skipped or produced no DeepL result. The existing
     * translate() method intentionally remains void for backwards compatibility.
     *
     * @param string[]|null $changedFields
     * @return TranslationResult
     * @throws \Throwable If target configuration, localization or DeepL translation fails.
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
        $languageIds = array_map(
            'intval',
            GeneralUtility::trimExplode(',', $languagesToTranslate, true)
        );
        if ($languageIds === []) {
            return TranslationResult::skipped('No target language was selected for translation.');
        }

        // Batch and manual full translations do not pass through the source-page DataHandler hook.
        if (
            $table === 'pages'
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
                $existedBefore = self::$translationRun->existed($table, $recordUid, (int)$languageId, (bool)$existingTranslation);
                $mainRecordColumns = $existedBefore
                    ? TranslationHelper::filterChangedTranslatableColumns($columns, $changedFields)
                    : $columns;
                $referenceChangedFields = $existedBefore ? $changedFields : null;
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
                        'No DeepL target language is configured for site language %d.',
                        (int)$languageId
                    ));
                }

                if ($this->hasDeepLTranslationWork($record, $table, (int)$languageId, $mainRecordColumns, $parentObject, $translateMode, $referenceChangedFields)) {
                    $this->ensureValidApiKey();
                }

                $translatedFieldsBefore = $this->translatedFieldCount;
                if (self::$translationRun->pending($table, $recordUid, (int)$languageId, $columns) !== $columns) {
                    // The same record may already have been translated through its parent.
                    $translationResult->markAsAssumedSuccessful();
                }

                if (!$existingTranslation) {
                    $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
                    $dataHandler->start([], []);
                    $localizedUid = $dataHandler->localize($table, $recordUid, $languageId);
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

                $localizedContents[$languageId][$recordUid] = $localizedUid;
                $this->translateAdditionalReferences(
                    $table,
                    $recordUid,
                    (int)$localizedContents[$languageId][$recordUid],
                    (int)$languageId,
                    $parentObject,
                    $translateMode,
                    $referenceChangedFields
                );

                $this->synchronizeLocalizedRelations(
                    $table,
                    $record,
                    $localizedUid,
                    (int)$languageId,
                    $translateMode
                );

                // Translate properties with given service
                $translatedColumns = $this->translateRecordProperties($record, (int)$languageId, $mainRecordColumns, $table, $localizedUid);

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
                        $skippedReason = 'No non-empty field values were translated by DeepL.';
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

    private function translateAdditionalReferences(
        string $table,
        int $recordUid,
        int $localizedUid,
        int $targetLanguageUid,
        ?DataHandler $parentObject,
        string $translateMode,
        ?array $changedFields = null,
        array $processedReferences = []
    ): void {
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

                foreach ($this->getReferenceUidsForTranslation($table, $recordUid, $referenceTable, $referenceColumn) as $referenceUid) {
                    if (!$this->shouldProcessReferenceColumn($changedFields, $referenceColumn, $referenceTable, (int)$referenceUid, $parentObject)) {
                        continue;
                    }

                    $translatedReferenceUid = $this->ensureLocalizedInlineReferenceRecord(
                        $referenceTable,
                        (int)$referenceUid,
                        $targetLanguageUid,
                        $foreignField,
                        $localizedUid,
                        $translateMode,
                        $table,
                        $recordUid
                    );

                    if ($translatedReferenceUid === null) {
                        continue;
                    }

                    if (!empty($columnsReference)) {
                        $recordReference = $this->getReferenceRecordForTranslation($referenceTable, (int)$referenceUid);
                        if (is_array($recordReference) && !self::isExcluded($referenceTable, $recordReference)) {
                            $pendingColumns = self::$translationRun->referenceColumns($referenceTable, (int)$referenceUid, $targetLanguageUid, $columnsReference);
                            $translatedColumns = $this->translateRecordProperties($recordReference, $targetLanguageUid, $pendingColumns, $referenceTable, $translatedReferenceUid);
                            if (count($translatedColumns)) {
                                Records::updateRecord($referenceTable, $translatedReferenceUid, $translatedColumns);
                                self::$translationRun->complete($referenceTable, (int)$referenceUid, $targetLanguageUid, array_keys($translatedColumns));
                            }
                        }
                    }

                    $this->translateAdditionalReferences(
                        $referenceTable,
                        (int)$referenceUid,
                        $translatedReferenceUid,
                        $targetLanguageUid,
                        $parentObject,
                        $translateMode,
                        self::$translationRun->changedFields($referenceTable, (int)$referenceUid, $targetLanguageUid),
                        $processedReferences
                    );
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
        string $foreignField,
        int $localizedParentUid,
        string $translateMode,
        string $parentTable,
        int $parentUid
    ): ?int {
        $referenceTranslation = Records::getRecordTranslation($referenceTable, $referenceUid, $targetLanguageUid);
        if (empty($referenceTranslation)) {
            $referenceTranslation = $this->findLocalizedInlineReferenceRecord(
                $referenceTable,
                $referenceUid,
                $targetLanguageUid,
                $foreignField,
                $localizedParentUid
            );
        }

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
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->start([], []);
            $translatedReferenceUid = $dataHandler->localize($referenceTable, $referenceUid, $targetLanguageUid);

            if ($translatedReferenceUid === false || $translatedReferenceUid === null) {
                $referenceTranslation = Records::getRecordTranslation($referenceTable, $referenceUid, $targetLanguageUid);
                if (empty($referenceTranslation)) {
                    $referenceTranslation = $this->findLocalizedInlineReferenceRecord(
                        $referenceTable,
                        $referenceUid,
                        $targetLanguageUid,
                        $foreignField,
                        $localizedParentUid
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
                $foreignField,
                $localizedParentUid,
                $isNewLocalization
            )
        );

        return (int)$translatedReferenceUid;
    }

    private function findLocalizedInlineReferenceRecord(
        string $referenceTable,
        int $referenceUid,
        int $targetLanguageUid,
        string $foreignField,
        int $localizedParentUid
    ): ?array {
        $sourceRecord = Records::getRecord($referenceTable, $referenceUid);
        if (!is_array($sourceRecord)) {
            return null;
        }

        $columns = $GLOBALS['TCA'][$referenceTable]['columns'] ?? [];
        $constraints = [
            'sys_language_uid' => $targetLanguageUid,
            $foreignField => $localizedParentUid,
        ];

        $ctrl = $GLOBALS['TCA'][$referenceTable]['ctrl'] ?? [];
        $parentField = $ctrl['transOrigPointerField'] ?? null;
        if ($parentField !== null) {
            $constraints[$parentField] = $referenceUid;
        }

        if (isset($columns['deleted'])) {
            $constraints['deleted'] = 0;
        }
        if (isset($columns['parenttable']) && isset($sourceRecord['parenttable'])) {
            $constraints['parenttable'] = $sourceRecord['parenttable'];
        }
        if (isset($columns['sorting']) && isset($sourceRecord['sorting'])) {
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
        string $foreignField,
        int $localizedParentUid,
        bool $isNewLocalization
    ): array {
        $fields = [
            $foreignField => $localizedParentUid,
        ];

        $ctrl = $GLOBALS['TCA'][$referenceTable]['ctrl'] ?? [];
        $parentField = $ctrl['transOrigPointerField'] ?? null;
        if ($parentField !== null) {
            $fields[$parentField] = $referenceUid;
        }

        $translationSourceField = $ctrl['translationSource'] ?? null;
        if ($translationSourceField !== null) {
            $fields[$translationSourceField] = $referenceUid;
        }

        // Only mirror the source visibility onto a freshly created localization, and
        // never force it visible when the source record has meanwhile disappeared.
        $disabledField = $ctrl['enablecolumns']['disabled'] ?? 'hidden';
        if ($isNewLocalization && isset($GLOBALS['TCA'][$referenceTable]['columns'][$disabledField])) {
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
        // create translation array from source record by keys from fielmap
        $translatedColumns = [];
        $deepLTranslatedFields = [];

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
                if ($this->isEmptySupportedTextTranslationValue($table, (string)$field, $value)) {
                    $translatedColumns[$field] = '';
                }
            }
        }

        if (count($toTranslate) > 0 && $deeplTargetLang !== null) {
            $this->ensureValidApiKey();
        }

        try {
            // prepare translated record with source record
            // create translation array from source record by keys from fielmap
            $result = null;
            $glossary = null;
            if (count($toTranslate) > 0 && $deeplTargetLang !== null) {
                $translator = DeeplApiHelper::createTranslator($this->apiKey);

                // get optional glossary from handled by 3rd party extension
                if ($deeplSourceLang && $deeplTargetLang && TranslationHelper::glossaryEnabled($this->pageId)) {
                    $glossary = $this->glossaryService->getGlossary($deeplSourceLang, $deeplTargetLang, $this->pageId, $translator);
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
                        $glossary
                    );
                    if ($translatedFlexForm !== null) {
                        $translatedColumns[$field] = $translatedFlexForm;
                        $deepLTranslatedFields[$field] = true;
                    }
                    unset($toTranslate[$field]);
                }

                $toTranslate = $this->extractAndReplaceTranslatableHtmlAttributes($toTranslate);
                $result = empty($toTranslate) ? [] : $this->translateItems($record, $table, $toTranslate, $deeplSourceLang, $deeplTargetLang, $glossary);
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
                    $deepLTranslatedFields[$field] = true;
                }
            }

            // add fields to copy in translation from extension configuration
            $fieldsToCopy = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('autotranslate', 'fieldsToCopy');
            $fields = $fieldsToCopy ? GeneralUtility::trimExplode(',', $fieldsToCopy, true) : [];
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

            $translatedFieldCount = count(array_intersect_key($translatedColumns, $deepLTranslatedFields));
            if ($translatedFieldCount > 0) {
                // Only stamp records for which DeepL produced at least one translated value.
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
        } catch (\Throwable $e) {
            throw $e;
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

    /**
     * Checks whether a configured field can enter the DeepL translation pipeline.
     *
     * Regular TCA text fields are limited to `input` and `text` fields without
     * integer evaluation. TCA `type=flex` columns are accepted here as containers;
     * their individual FlexForm child fields are filtered later from the resolved
     * FlexForm data structure.
     */
    private function isSupportedTextTranslationField(string $table, string $field): bool
    {
        $fieldConfiguration = $this->fieldConfigurationForRecord([], $table, $field);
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
        return ($this->fieldConfigurationForRecord([], $table, $field)['type'] ?? null) === 'flex';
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

    private function hasDeepLTranslationWork(
        array $record,
        string $table,
        int $targetLanguageUid,
        array $columns,
        ?DataHandler $parentObject,
        string $translateMode,
        ?array $changedFields = null
    ): bool {
        if ($this->recordHasDeepLTranslationWork($record, $table, $targetLanguageUid, $columns)) {
            return true;
        }

        return $this->referencesHaveDeepLTranslationWork($record, $table, (int)$record['uid'], $targetLanguageUid, $parentObject, $translateMode, $changedFields);
    }

    private function referencesHaveDeepLTranslationWork(
        array $record,
        string $table,
        int $recordUid,
        int $targetLanguageUid,
        ?DataHandler $parentObject,
        string $translateMode,
        ?array $changedFields = null,
        array $processedReferences = []
    ): bool {
        $processedKey = $table . ':' . $recordUid . ':' . $targetLanguageUid;
        if (isset($processedReferences[$processedKey])) {
            return false;
        }
        $processedReferences[$processedKey] = true;

        foreach (TranslationHelper::additionalReferenceTables() as $referenceTable) {
            $columnsReference = TranslationHelper::translationTextfields($this->pageId, $referenceTable);
            $autotranslateReferences = TranslationHelper::translationReferenceColumns($this->pageId, $table, $referenceTable);
            if (empty($autotranslateReferences)) {
                continue;
            }

            foreach ($autotranslateReferences as $referenceColumn) {
                foreach ($this->getReferenceUidsForTranslation($table, $recordUid, $referenceTable, $referenceColumn) as $referenceUid) {
                    if (!$this->shouldProcessReferenceColumn($changedFields, $referenceColumn, $referenceTable, (int)$referenceUid, $parentObject)) {
                        continue;
                    }

                    $referenceTranslation = Records::getRecordTranslation($referenceTable, (int)$referenceUid, $targetLanguageUid);
                    if ($translateMode === self::TRANSLATE_MODE_UPDATE_ONLY && empty($referenceTranslation)) {
                        continue;
                    }

                    $recordReference = $this->getReferenceRecordForTranslation($referenceTable, (int)$referenceUid);

                    if (!is_array($recordReference)) {
                        continue;
                    }

                    $pendingReferenceColumns = self::isExcluded($referenceTable, $recordReference)
                        ? []
                        : self::$translationRun->referenceColumns($referenceTable, (int)$referenceUid, $targetLanguageUid, $columnsReference ?? []);
                    if (!empty($pendingReferenceColumns) && $this->recordHasDeepLTranslationWork($recordReference, $referenceTable, $targetLanguageUid, $pendingReferenceColumns)) {
                        return true;
                    }

                    if ($this->referencesHaveDeepLTranslationWork($recordReference, $referenceTable, (int)$referenceUid, $targetLanguageUid, $parentObject, $translateMode, self::$translationRun->changedFields($referenceTable, (int)$referenceUid, $targetLanguageUid), $processedReferences)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function recordHasDeepLTranslationWork(array $record, string $table, int $targetLanguageUid, array $columns): bool
    {
        if ($this->deeplTargetLanguage($targetLanguageUid) === null) {
            return false;
        }

        $columns = self::$translationRun !== null
            ? self::$translationRun->pending($table, (int)$record['uid'], $targetLanguageUid, $columns)
            : $columns;
        $toTranslateObject = array_intersect_key($record, array_flip($columns));
        $toTranslate = array_filter(
            $toTranslateObject,
            fn($value, $field) => $this->isSupportedTextTranslationValue($table, (string)$field, $value),
            ARRAY_FILTER_USE_BOTH
        );

        return count($toTranslate) > 0;
    }

    private function getReferenceUidsForTranslation(string $table, int $recordUid, string $referenceTable, string $referenceColumn): array
    {
        $type = $GLOBALS['TCA'][$table]['columns'][$referenceColumn]['config']['type'] ?? null;
        $foreignField = $this->getForeignFieldForReferenceColumn($table, $referenceColumn, $referenceTable);
        if ($foreignField === null) {
            return [];
        }

        switch ($type) {
            case 'file':
                return Records::getRecords($referenceTable, 'uid', [
                    "{$foreignField} = " . $recordUid,
                    "deleted = 0",
                    "sys_language_uid = 0",
                    "tablenames = '{$table}'",
                    "fieldname = '{$referenceColumn}'",
                ]);
            case 'inline':
                $constraints = [
                    "{$foreignField} = " . $recordUid,
                    "deleted = 0",
                    "sys_language_uid = 0",
                ];

                if (isset($GLOBALS['TCA'][$referenceTable]['columns']['fieldname'])) {
                    $constraints[] = "fieldname = '{$referenceColumn}'";
                }

                return Records::getRecords($referenceTable, 'uid', $constraints);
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
     * Validate the configured DeepL API key exactly once per Translator
     * instance and re-use the cached usage details on every subsequent
     * DeepL invocation. Throws RuntimeException if the key is unusable.
     */
    private function ensureValidApiKey(): void
    {
        if ($this->deeplApiKeyDetails === null) {
            $this->deeplApiKeyDetails = DeeplApiHelper::checkApiKey($this->apiKey);
        }

        $details = $this->deeplApiKeyDetails;
        if ($details['error']) {
            LogUtility::log($this->logger, 'DeepL API Key is not valid: {error}', [
                'error' => $details['error']
            ], LogUtility::MESSAGE_ERROR);
            throw new \RuntimeException('DeepL API Key is not valid: ' . $details['error']);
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
    }

    /**
     * Translates supported child values inside one FlexForm XML column.
     *
     * Only child fields allowed by the resolved FlexForm data structure are sent
     * to DeepL. Plain `input` and `text` values are translated as text, while
     * richtext-enabled `text` values are translated with HTML handling via the
     * explicit richtext map passed to translateItems().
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
        ?Glossary $glossary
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
                $glossary,
                [$fieldName => $isRichtext]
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
     * Supports TYPO3 v14's direct string `ds` value as well as the older
     * single or multi-entry `ds` array with optional `ds_pointerField`.
     */
    private function resolveFlexFormDataStructure(array $record, string $table, string $columnName): ?\SimpleXMLElement
    {
        $fieldConfig = $this->fieldConfigurationForRecord($record, $table, $columnName);
        $dataStructures = $fieldConfig['ds'] ?? null;
        if (is_string($dataStructures)) {
            return $this->parseFlexFormDataStructure($dataStructures);
        }

        if (!is_array($dataStructures)) {
            return null;
        }

        $key = $this->resolveFlexFormDataStructureKey($record, $fieldConfig, $dataStructures);
        if ($key === null || empty($dataStructures[$key]) || !is_string($dataStructures[$key])) {
            return null;
        }

        return $this->parseFlexFormDataStructure($dataStructures[$key]);
    }

    /**
     * Parses a FlexForm data structure from inline XML or a FILE: reference.
     *
     * @param string $dataStructure Inline FlexForm XML or a TYPO3 FILE: reference.
     * @return \SimpleXMLElement|null Parsed data structure or null if it cannot be resolved.
     */
    private function parseFlexFormDataStructure(string $dataStructure): ?\SimpleXMLElement
    {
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
     * Resolves the effective TCA field configuration for a concrete record.
     *
     * The base column configuration is merged with type-specific
     * columnsOverrides, for example TYPO3 v14 FlexForm definitions configured
     * below tt_content types.
     *
     * @param array $record Record values used to resolve the TCA type.
     * @param string $table Table name of the configured field.
     * @param string $columnName Column name of the configured field.
     * @return array Effective TCA field config or an empty array if unavailable.
     */
    private function fieldConfigurationForRecord(array $record, string $table, string $columnName): array
    {
        $fieldConfig = $GLOBALS['TCA'][$table]['columns'][$columnName]['config'] ?? [];
        if (!is_array($fieldConfig)) {
            return [];
        }

        $typeField = $GLOBALS['TCA'][$table]['ctrl']['type'] ?? null;
        if (!is_string($typeField) || $typeField === '') {
            return $fieldConfig;
        }

        $typeValue = (string)($record[$typeField] ?? '');
        if ($typeValue === '') {
            return $fieldConfig;
        }

        $overrideConfig = $GLOBALS['TCA'][$table]['types'][$typeValue]['columnsOverrides'][$columnName]['config'] ?? null;
        if (!is_array($overrideConfig)) {
            return $fieldConfig;
        }

        return array_replace_recursive($fieldConfig, $overrideConfig);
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
     * Checks whether a FlexForm child value should be sent to DeepL.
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
     * Richtext fields are translated separately with DeepL HTML handling. The
     * optional richtext map is used for virtual FlexForm child field names that
     * do not exist as real TCA columns.
     */
    private function translateItems(
        array $record,
        string $table,
        array $toTranslate,
        ?string $deeplSourceLang,
        string $deeplTargetLang,
        ?Glossary $glossary,
        ?array $richtextMap = null
    ): array
    {
        $translator = DeeplApiHelper::createTranslator($this->apiKey);
        $baseOptions = [
            TranslateTextOptions::SPLIT_SENTENCES => true,
        ];

        if ($glossary) {
            $baseOptions[TranslateTextOptions::GLOSSARY] = $glossary->glossaryId;
        }
        $htmlOptions = array_merge($baseOptions, [
            TranslateTextOptions::TAG_HANDLING => 'html',
        ]);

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

        // Translation Cache Service
        $cacheService = GeneralUtility::makeInstance(\ThieleUndKlose\Autotranslate\Service\TranslationCacheService::class);

        // Translate Text Fields with Cache
        $translatedTextFields = [];
        if (!empty($toTranslateText)) {
            $translatedTextFields = $this->translateWithCache(
                array_values($toTranslateText),
                $deeplSourceLang,
                $deeplTargetLang,
                $baseOptions,
                $translator,
                $cacheService
            );
        }

        // Translate HTML Fields with Cache
        $translatedHtmlFields = [];
        if (!empty($toTranslateHtml)) {
            $translatedHtmlFields = $this->translateWithCache(
                array_values($toTranslateHtml),
                $deeplSourceLang,
                $deeplTargetLang,
                $htmlOptions,
                $translator,
                $cacheService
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
     * Translate texts with caching support
     */
    private function translateWithCache(
        array $texts,
        ?string $sourceLang,
        string $targetLang,
        array $options,
        \DeepL\Translator $translator,
        TranslationCacheService $cacheService
    ): array {
        if (empty($texts)) {
            return [];
        }

        // Check for complete cache hit first
        $completeCacheKey = $cacheService->generateCacheKey($texts, $sourceLang, $targetLang, $options);
        $completeCache = $cacheService->getCachedTranslation($completeCacheKey);

        if ($completeCache !== null) {
            LogUtility::log($this->logger, 'Complete cache hit for {count} texts', ['count' => count($texts)]);
            return $completeCache;
        }

        // Check for partial cache hits
        $partialCache = $cacheService->getPartialCacheHits($texts, $sourceLang, $targetLang, $options);

        $finalResults = array_fill(0, count($texts), null);

        // Fill cached results
        foreach ($partialCache['cached'] as $index => $result) {
            $finalResults[$index] = $result;
        }

        // Translate uncached texts
        if (!empty($partialCache['uncached'])) {
            LogUtility::log($this->logger, 'Translating {uncached} texts, {cached} from cache', [
                'uncached' => count($partialCache['uncached']),
                'cached' => count($partialCache['cached'])
            ]);

            $freshTranslations = $translator->translateText(
                $partialCache['uncached'],
                $sourceLang,
                $targetLang,
                $options
            );

            // Fill fresh results and cache them individually
            foreach ($freshTranslations as $resultIndex => $result) {
                $originalIndex = $partialCache['mapping'][$resultIndex];
                $finalResults[$originalIndex] = $result;
            }

            // Cache individual translations
            $cacheService->cacheIndividualTranslations(
                $partialCache['uncached'],
                $freshTranslations,
                $sourceLang,
                $targetLang,
                $options
            );
        }

        // Cache complete result (filter out null values to prevent cache corruption)
        $validResults = array_filter($finalResults, fn($result) => $result !== null);
        if (count($validResults) === count($finalResults)) {
            // Only cache if all results are valid
            $cacheService->setCachedTranslation($completeCacheKey, $finalResults);
        } else {
            LogUtility::log($this->logger, 'Not caching complete result due to null values: {valid}/{total}', [
                'valid' => count($validResults),
                'total' => count($finalResults)
            ]);
        }

        return $finalResults;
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
        $fieldConfig = $this->fieldConfigurationForRecord($record, $table, $columnName);
        if (!$fieldConfig) {
            return false;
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
