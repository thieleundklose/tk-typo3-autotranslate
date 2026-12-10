<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Controller;

use Exception;
use ThieleUndKlose\Autotranslate\Domain\Model\BatchItem;
use ThieleUndKlose\Autotranslate\Domain\Repository\BatchItemRepository;
use ThieleUndKlose\Autotranslate\Domain\Repository\LogRepository;
use ThieleUndKlose\Autotranslate\Service\BatchTranslationService;
use ThieleUndKlose\Autotranslate\Service\TranslationCacheService;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderFactory;
use ThieleUndKlose\Autotranslate\Utility\FlashMessageUtility;
use ThieleUndKlose\Autotranslate\Utility\LogUtility;
use ThieleUndKlose\Autotranslate\Utility\PageUtility;
use ThieleUndKlose\Autotranslate\Utility\TranslationHelper;
use ThieleUndKlose\Autotranslate\Utility\Translator;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Log\LogLevel;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Property\TypeConverter\DateTimeConverter;
use TYPO3\CMS\Extbase\Persistence\Generic\PersistenceManager;

/**
 * Class BatchTranslationBaseController for backend modules
 */
class BatchTranslationBaseController extends ActionController
{

    /**
     * @var TranslationCacheService
     */
    protected $translationCacheService;


    /**
     * @param TranslationCacheService $translationCacheService
     * @return void
     */
    public function injectTranslationCacheService(TranslationCacheService $translationCacheService): void
    {
        $this->translationCacheService = $translationCacheService;
    }

    /**
     * @var PersistenceManager
     */
    protected $persistenceManager;

    /**
     * Inject the persistence manager
     *
     * @param PersistenceManager $persistenceManager
     */
    public function injectPersistenceManager(PersistenceManager $persistenceManager)
    {
        $this->persistenceManager = $persistenceManager;
    }

    /**
     * @var BatchTranslationService
     */
    protected $batchTranslationService;

    /**
     * @param BatchTranslationService $batchTranslationService
     * @return void
     */
    public function injectBatchTranslationService(BatchTranslationService $batchTranslationService): void
    {
        $this->batchTranslationService = $batchTranslationService;
    }

    /**
     * @var BatchItemRepository
     */
    protected $batchItemRepository;

    /**
     * @param BatchItemRepository $batchItemRepository
     * @return void
     */
    public function injectBatchItemRepository(BatchItemRepository $batchItemRepository): void
    {
        $this->batchItemRepository = $batchItemRepository;
    }

    /**
     * @var LogRepository
     */
    protected $logRepository;

    /**
     * @param LogRepository $logRepository
     * @return void
     */
    public function injectLogRepository(LogRepository $logRepository): void
    {
        $this->logRepository = $logRepository;
    }

    /**
     * @var Typo3Version
     */
    protected $typo3Version;

    /**
     * @var Array
     */
    protected $queryParams;

    /**
     * @var integer
     */
    protected int $pageUid = 0;

    /**
     * @var integer
     */
    protected int $levels = 0;

    /**
     * default module name of backend module overwritten by legacy typo3 version module names
     */
    protected $moduleName = 'web_autotranslate';

    /**
     * levels for recursive menu
     * @var array
     */
    protected array $menuLevelItems = [0, 1, 2, 3, 4, 250];

    /**
     * @var array
     */
    protected array $deeplApiKeyDetails = [];

    protected function getRecursiveOptions(): array
    {
        return array_combine(
            $this->menuLevelItems,
            array_map(
                fn(int $item) => $this->getLanguageService()->sL(
                    'LLL:EXT:autotranslate/Resources/Private/Language/locallang_mod.xlf:mlang_labels_menu_level.' . $item
                ),
                $this->menuLevelItems
            )
        );
    }

    protected function getLevelFilterItems(): array
    {
        $items = [];

        foreach ($this->getRecursiveOptions() as $level => $label) {
            $href = $this->uriBuilder->reset()->uriFor(
                'default',
                [
                    'id' => $this->pageUid,
                    'levels' => (int)$level,
                ],
                'BatchTranslation'
            );

            $items[] = [
                'label' => $label,
                'href' => $href,
                'selected' => $this->levels === (int)$level,
            ];
        }

        return $items;
    }


    /**
     * get log data
     * @return array
     */
    public function getLogData(): array
    {
        $this->handleLogActionArguments();

        $rowPage = BackendUtility::getRecordWSOL('pages', $this->pageUid);

        $data = [
            'pageUid' => $this->pageUid,
            'levels' => $this->levels,
            'pageTitle' => $rowPage['title'] ?? '',
        ];

        if ($this->moduleName !== null) {
            $data['moduleName'] = $this->moduleName;
        }

        $logs = $this->logRepository->findAll();
        foreach ($logs as &$log) {
            if (isset($log['time_micro'])) {
                $log['time_seconds'] = (int)$log['time_micro'];
            }

            // Decode log data depending on TYPO3 version
            if (!empty($log['data'])) {
                if ($this->typo3Version->getMajorVersion() >= 13) {
                    // TYPO3 v13: JSON format
                    $decoded = json_decode($log['data'], true);
                    $log['dataDecoded'] = is_array($decoded) ? $decoded : [];
                } else {

                    // TYPO3 v12: Log data is typically in var_export format with a "- " prefix.
                    // The prefix is removed before attempting to decode the data as JSON.
                    if (strpos($log['data'], '- ') === 0) {
                        $log['data'] = substr($log['data'], 2); // Remove "- "
                    }

                    // Attempt to decode the log data as JSON after removing the prefix.
                    $decoded = json_decode($log['data'], true);
                    $log['dataDecoded'] = is_array($decoded) ? $decoded : [];
                }
            } else {
                $log['dataDecoded'] = [];
            }

            // Interpolate message placeholders
            $log['parsed_message'] = LogUtility::interpolate($log['message'], $log['dataDecoded']);
            $this->addLogLevelPresentation($log);

            if (isset($log['time_micro'])) {
                $dt = \DateTime::createFromFormat('U.u', sprintf('%.6f', $log['time_micro']));
                $log['formattedDate'] = $dt ? $dt->format('Y-m-d H:i:s.u') : '';
            }
        }
        unset($log);

        $data['logItemsCount'] = $this->logRepository->countAll();

        $logsGroupedByRequestId = [];
        foreach ($logs as $log) {
            $logsGroupedByRequestId[$log['request_id']][] = $log;
        }
        $data['logsGroupedByRequestId'] = $logsGroupedByRequestId;

        return $data;
    }

    private function addLogLevelPresentation(array &$log): void
    {
        $level = (int)($log['level'] ?? LogLevel::normalizeLevel(LogLevel::INFO));
        $log['levelLabel'] = LogLevel::isValidLevel($level) ? LogLevel::getName($level) : 'UNKNOWN';
        $log['levelBadgeClass'] = 'badge-info';
        $log['levelRowClass'] = '';

        if ($level <= LogLevel::normalizeLevel(LogLevel::ERROR)) {
            $log['levelBadgeClass'] = 'badge-danger';
            $log['levelRowClass'] = 'danger';
        } elseif ($level === LogLevel::normalizeLevel(LogLevel::WARNING)) {
            $log['levelBadgeClass'] = 'badge-warning';
            $log['levelRowClass'] = 'warning';
        } elseif ($level === LogLevel::normalizeLevel(LogLevel::DEBUG)) {
            $log['levelBadgeClass'] = 'badge-secondary';
        }
    }

    /**
     * get batch translation data
     * @return array
     */
    public function getBatchTranslationData(): array
    {
        $this->handleActionArguments();

        if ($this->pageUid === 0) {
            return [];
        }

        $data = [];

        if ($this->moduleName !== null) {
            $data['moduleName'] = $this->moduleName;
        }

        $pageId = $this->request->hasArgument('id') ? (int)$this->request->getArgument('id') : 0;

        $batchItems = $this->batchItemRepository->findAll();
        $batchItemsRecursive = $this->batchItemRepository->findAllRecursive(
            $this->levels,
            $pageId
        );

        $siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
        try {
            $siteConfiguration = $siteFinder->getSiteByPageId($this->pageUid);
            $data['rootPageId'] = $siteConfiguration->getRootPageId();
        } catch(Exception $e) {
            $this->addFlashMessage(
                'No site configuration found',
                'Please select a configured page first or create a new configuration for this page.',
                FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_WARNING)
            );

        }

        $backendUser = $this->getBackendUserAuthentication();

        // Filter languages by users access rights
        $languages = isset($data['rootPageId']) ? TranslationHelper::possibleTranslationLanguages($siteConfiguration->getLanguages()) : [];
        $languages = array_filter(
            $languages,
            fn($languageId) => $backendUser->checkLanguageAccess((int)$languageId),
            ARRAY_FILTER_USE_KEY
        );

        if (empty($languages)) {
            $this->addFlashMessage(
                'No target language available',
                'Please choose another page or contact the administrator.',
                FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_WARNING)
            );
        }

        // Filter items by users access rights
        $batchItemsRecursive = array_filter($batchItemsRecursive->toArray(), function ($batchItem) use ($backendUser, $languages) {
            $rowBatchItem = BackendUtility::getRecordWSOL('pages', $batchItem->getPid());
            return isset($languages[$batchItem->getSysLanguageUid()]) && $backendUser->doesUserHaveAccess($rowBatchItem, Permission::CONTENT_EDIT);
        });

        $rowPage = BackendUtility::getRecordWSOL('pages', $this->pageUid);
        if ($backendUser->doesUserHaveAccess($rowPage, Permission::CONTENT_EDIT)) {
            $batchItem = new BatchItem();
            $batchItem->setPid($this->pageUid);
            $batchItem->setTranslate(new \DateTime());
        } else {
            $this->addFlashMessage(
                'No translations available on selected page',
                'Please choose another page or contact the administrator.',
                FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_WARNING)
            );
        }

        // merge modified params
        $data = array_merge(
            $data,
            [
                'batchItems' => $batchItems,
                'batchItemsRecursive' => $batchItemsRecursive,
                'pageUid' => $this->pageUid,
                'levels' => $this->levels,
                'levelFilterItems' => $this->getLevelFilterItems(),
                'queryParams' =>  $this->queryParams,
                'pageTitle' => $rowPage['title'],
                'createForm' => [
                    'pages' => isset($batchItem) ? [
                        $batchItem->getPid() => $batchItem->getPageTitle()
                    ] : null,
                    'recursive' => $this->getRecursiveOptions(),
                    'priority' => [
                        BatchItem::PRIORITY_LOW => $this->getLanguageService()->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_db.xlf:autotranslate_batch.priority.' . BatchItem::PRIORITY_LOW),
                        BatchItem::PRIORITY_MEDIUM => $this->getLanguageService()->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_db.xlf:autotranslate_batch.priority.' . BatchItem::PRIORITY_MEDIUM),
                        BatchItem::PRIORITY_HIGH => $this->getLanguageService()->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_db.xlf:autotranslate_batch.priority.' . BatchItem::PRIORITY_HIGH),
                    ],
                    'targetLanguage' => array_map(fn($item) => $item->getTitle(), $languages),
                    'mode' => [
                        Translator::TRANSLATE_MODE_BOTH => $this->getLanguageService()->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_db.xlf:autotranslate_batch.mode.' . Translator::TRANSLATE_MODE_BOTH),
                        Translator::TRANSLATE_MODE_UPDATE_ONLY => $this->getLanguageService()->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_db.xlf:autotranslate_batch.mode.' . Translator::TRANSLATE_MODE_UPDATE_ONLY)
                    ],
                    'frequency' => [
                        BatchItem::FREQUENCY_ONCE => $this->getLanguageService()->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_db.xlf:autotranslate_batch.frequency.' . BatchItem::FREQUENCY_ONCE),
                        BatchItem::FREQUENCY_WEEKLY => $this->getLanguageService()->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_db.xlf:autotranslate_batch.frequency.' . BatchItem::FREQUENCY_WEEKLY),
                        BatchItem::FREQUENCY_DAILY => $this->getLanguageService()->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_db.xlf:autotranslate_batch.frequency.' . BatchItem::FREQUENCY_DAILY),
                        BatchItem::FREQUENCY_RECURRING => $this->getLanguageService()->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_db.xlf:autotranslate_batch.frequency.' . BatchItem::FREQUENCY_RECURRING),
                    ],
                    'translateDateFormat' => $this->getTranslateDateFormatForRendering(),
                    'translateInputType' => $this->getTranslateInputTypeForRendering(),
                    'redirectAction' => $this->request->getControllerActionName(),
                    'batchItem' =>  $batchItem ?? null,
                ],
            ]
        );

        return $data;
    }

    protected function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }

    protected function getBackendUserAuthentication(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }

    /**
     * Add batch translation items by form data to queue
     * @param BatchItem $batchItem
     * @param int $levels
     * @return void
     */
    protected function createActionAbstract(BatchItem $batchItem, int $levels): void
    {
        $rootPageUid = $this->pageUid ?: $batchItem->getPid();

        $context = GeneralUtility::makeInstance(Context::class);

        // calc offset
        $timezone = new \DateTimeZone($context->getPropertyFromAspect('date', 'timezone'));
        $datetime = new \DateTime('now');
        $offset = $timezone->getOffset($datetime);

        // modify time with offset
        if ($offset){
            $translateTime = $batchItem->getTranslate();
            $translateTime->modify("-{$offset} seconds");
            $batchItem->setTranslate($translateTime);
        }

        $this->batchItemRepository->add($batchItem);
        $counter = 1;

        if ($levels > 0)  {
            $subPages = PageUtility::getSubpageIds($rootPageUid, $levels - 1);
            $backendUser = $this->getBackendUserAuthentication();
            foreach ($subPages as $subPageUid) {
                $rowSubPage = BackendUtility::getRecordWSOL('pages', $subPageUid);
                if (!$backendUser->doesUserHaveAccess($rowSubPage, Permission::CONTENT_EDIT)) {
                    continue;
                }
                $counter++;
                $batchItem = clone $batchItem;
                $batchItem->setPid($subPageUid);
                $this->batchItemRepository->add($batchItem);
            }
        }

        $this->addFlashMessage(
            'Queue items created',
            $counter . ' items created with given parameters for page with uid ' . $rootPageUid . '.',
        );
    }

    protected function initializeCreateAction(): void
    {
        $translateFormat = $this->detectSubmittedTranslateFormat();

        $this->arguments
            ->getArgument('batchItem')
            ->getPropertyMappingConfiguration()
            ->forProperty('translate')
            ->setTypeConverterOption(
                DateTimeConverter::class,
                DateTimeConverter::CONFIGURATION_DATE_FORMAT,
                $translateFormat
            );
    }

    protected function getTranslateDateFormatForRendering(): string
    {
        return $this->typo3Version->getMajorVersion() >= 14
            ? 'Y-m-d\TH:i:s'
            : 'Y-m-d\TH:i:s\Z';
    }

    protected function getTranslateInputTypeForRendering(): string
    {
        return $this->typo3Version->getMajorVersion() >= 14 ? 'datetime-local' : 'datetime';
    }

    protected function detectSubmittedTranslateFormat(): string
    {
        $translateValue = $this->queryParams['batchItem']['translate'] ?? null;
        if (!is_string($translateValue) || $translateValue === '') {
            return $this->getTranslateDateFormatForRendering();
        }

        if (preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', $translateValue) === 1) {
            return \DateTimeInterface::W3C;
        }

        return 'Y-m-d\TH:i:s';
    }

    /**
     * Function will be called before every other action
     */
    protected function initializeAction(): void
    {
        $this->typo3Version = GeneralUtility::makeInstance(Typo3Version::class);

        $this->queryParams = array_merge_recursive($this->request->getQueryParams(), $this->request->getParsedBody() ?? []);

        if (isset($this->queryParams['id'])){
            $this->pageUid = (int)$this->queryParams['id'];
        }
        if ($this->request->hasArgument('id')) {
            $this->pageUid = (int)$this->request->getArgument('id');
        }

        // get levels from session
        $levelsFromSession = $this->getBackendUserAuthentication()->getSessionData('autotranslate.levels');
        if ($levelsFromSession !== null) {
            $this->levels = $levelsFromSession;
        }

        // check query params for given levels and store it in session
        if (isset($this->queryParams['levels'])) {
            $this->levels = (int)$this->queryParams['levels'];
            $this->getBackendUserAuthentication()->setAndSaveSessionData('autotranslate.levels', $this->levels);
        }
        if ($this->request->hasArgument('levels')) {
            $this->levels = (int)$this->request->getArgument('levels');
            $this->getBackendUserAuthentication()->setAndSaveSessionData('autotranslate.levels', $this->levels);
        }

        parent::initializeAction();
    }

    /**
     * Add translation cache information as flash message
     */
    protected function addCacheInfoMessage(): void
    {
        $cacheStats = $this->translationCacheService->getCacheStatistics();

        if (!$cacheStats['enabled']) {
            $this->addFlashMessage(
                'Translation Cache: Disabled',
                'Cache is disabled in extension configuration. All translations will use the API directly.',
                FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_INFO)
            );
            return;
        }

        $title = 'Translation Cache: Active';
        $description = [];

        $description[] = sprintf('Entries: %d', $cacheStats['entries']);
        $description[] = sprintf('Size: %s', $cacheStats['size_formatted']);

        $this->addFlashMessage(
            $title,
            implode(' | ', $description),
            FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_INFO)
        );
    }

    protected function addDeeplApiKeyInfoMessage(): void
    {
        $apiKeyDetails = \ThieleUndKlose\Autotranslate\Utility\TranslationHelper::apiKey($this->pageUid ?? null);
        $apiKey = $apiKeyDetails['key'] ?? null;

        $this->deeplApiKeyDetails = TranslationProviderFactory::checkConfiguration($apiKey);

        if (TranslationProviderFactory::usesCustomProvider()) {
            if ($this->deeplApiKeyDetails['error']) {
                $this->addFlashMessage(
                    'Translation provider',
                    $this->deeplApiKeyDetails['error'],
                    FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_ERROR)
                );
            }
            return;
        }

        if ($apiKey) {
            $maskedApiKey = '';
            $count = 0;
            for ($i = 0; $i < strlen($apiKey); $i++) {
                $char = $apiKey[$i];
                if ($char === '-') {
                    $maskedApiKey .= '-';
                } elseif ($count < 20) {
                    $maskedApiKey .= '*';
                    $count++;
                } else {
                    $maskedApiKey .= $char;
                }
            }
        } else {
            $maskedApiKey = '(not set)';
        }

        $description = [];
        $messageType = FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_INFO);

        if ($this->deeplApiKeyDetails['usage']) {
            $usage = $this->deeplApiKeyDetails['usage'];
            if (is_object($usage) && method_exists($usage, '__toString')) {
                $usage = (string)$usage;
            }
            $usage = str_replace(PHP_EOL, ' ', $usage);
            $usage = str_replace('Characters: ', '', $usage);
            $description[] = trim($usage) . ' Characters';
        }
        if ($this->deeplApiKeyDetails['error']) {
            $description[] = $this->deeplApiKeyDetails['error'];
            $messageType = FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_ERROR);
        }

        if (!empty($description)) {
            $this->addFlashMessage(
                'DeepL API Key: ' . $maskedApiKey,
                implode(PHP_EOL, $description),
                $messageType
            );
        }
    }

    /**
     * Collect batch items from given argument
     *
     * @param string $argument
     * @return array
     */
    private function getBatchItemsFromArgument(string $argument): array
    {
        $items = [];
        if ($this->request->hasArgument($argument)) {
            $uids = GeneralUtility::trimExplode(',', $this->request->getArgument($argument));
            foreach ($uids as $uid) {
                $item = $this->batchItemRepository->findByUid((int)$uid);
                if ($item instanceof BatchItem) {
                    $items[] = $item;
                }
            }
        }
        return $items;

    }

    /**
     * Function to handle actions like delete, execute or other
     */
    protected function handleActionArguments()
    {
        $reload = false;

        // Handle cache clearing
        if ($this->request->hasArgument('clearCache')) {
            $cleared = $this->translationCacheService->clearCache();
            if ($cleared) {
                $this->addFlashMessage(
                    'Cache cleared successfully',
                    'Translation cache has been emptied.',
                    FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_OK)
                );
            } else {
                $this->addFlashMessage(
                    'Failed to clear cache',
                    'Translation cache could not be cleared.',
                    FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_ERROR)
                );
            }
            $reload = true;
        }

        if ($this->request->hasArgument('delete')) {
            $items = $this->getBatchItemsFromArgument('delete');
            foreach ($items as $item) {
                $this->batchItemRepository->remove($item);
                $this->addFlashMessage(
                    'Successfully deleted',
                    sprintf('Item with uid %s was deleted.', $item->getUid())
                );
                $reload = true;
            }
        }

        try {
            if ($this->request->hasArgument('execute')) {
                $items = $this->getBatchItemsFromArgument('execute');
                foreach ($items as $item) {
                    if (!$item->isExecutable()) {
                        $this->addFlashMessage(
                            'Item can not be translated',
                            sprintf('Item with uid %s could not be translated. Check the error and reset it.', $item->getUid()),
                            FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_ERROR)
                        );
                        continue;
                    }

                    $res = $this->batchTranslationService->translate($item);
                    if ($res === true) {
                        $item->markAsTranslated();
                        $warning = $this->batchTranslationService->getLastWarning();
                        if ($warning !== null) {
                            $this->addFlashMessage(
                                'Translation completed with warning',
                                sprintf('Item with uid %s: %s', $item->getUid(), $warning),
                                FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_WARNING)
                            );
                        } elseif (($notice = $this->batchTranslationService->getLastNotice()) !== null) {
                            $this->addFlashMessage(
                                'Translation completed with notice',
                                sprintf('Item with uid %s: %s', $item->getUid(), $notice),
                                FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_NOTICE)
                            );
                        } else {
                            $this->addFlashMessage(
                                'Successfully translated',
                                sprintf('Item with uid %s was translated.', $item->getUid()),
                            );
                        }
                    } else {
                        $this->addFlashMessage(
                            'Error while translating',
                            sprintf(
                                'Item with uid %s could not be translated: %s',
                                $item->getUid(),
                                $item->getError()
                            ),
                            FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_ERROR)
                        );
                    }
                    $this->batchItemRepository->update($item);
                }


            }
        } catch (Exception $e) {
            $this->addFlashMessage(
                'Error during translation',
                'An error occurred while translating the items: ' . $e->getMessage(),
                FlashMessageUtility::adjustSeverityForTypo3Version(FlashMessageUtility::MESSAGE_ERROR)
            );
        }

        if ($this->request->hasArgument('reset')) {
            $items = $this->getBatchItemsFromArgument('reset');
            foreach ($items as $item) {
                $item->setTranslated();
                $item->setError('');
                $this->addFlashMessage(
                    'Reset successful',
                    sprintf('Translated date for item with uid %s was removed.', $item->getUid())
                );
                $this->batchItemRepository->update($item);
            }
        }

        if ($reload) {
            $this->persistenceManager->persistAll();
            $this->reloadPage();
        }

        $this->addCacheInfoMessage();
    }

    /**
     * Function to handle actions like delete, execute or other
     */
    protected function handleLogActionArguments()
    {
        $reload = false;

        if ($this->request->hasArgument('delete')) {
            $uids = GeneralUtility::trimExplode(',', $this->request->getArgument('delete'));
            foreach ($uids as $uid) {
                $this->logRepository->deleteByRequestId($uid);
                $reload = true;
            }
            if ($reload) {
                $this->addFlashMessage(
                    'Successfully deleted',
                    sprintf('%s log entries were deleted.', count($uids))
                );
            }

        }

        if ($this->request->hasArgument('deleteAll')) {
            $this->logRepository->deleteAll();
            $reload = true;
            $this->addFlashMessage(
                'Successfully deleted',
                'Log entries were deleted.'
            );
        }

        if ($reload) {
            $this->persistenceManager->persistAll();
            $this->reloadPage();
        }
    }

    /**
     * Reload the current page.
     *
     * @param int $pageUid
     */
    protected function reloadPage()
    {
        $this->redirectToPage($this->pageUid);
    }

    /**
     * Redirects to the specified page UID.
     *
     * @param int $pageUid
     */
    protected function redirectToPage(int $pageUid)
    {

        $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);
        $arguments = [
            'id' => $pageUid,
            'action' => $this->request->getControllerActionName()
        ];

        $uri = $uriBuilder->buildUriFromRoute($this->moduleName, $arguments);

        header('Location: ' . $uri);
        exit;
    }

    /**
     * Get common template variables including cache information
     */
    protected function getCommonTemplateVariables(array $data = []): array
    {
        $cacheStats = $this->translationCacheService->getCacheStatistics();

        return array_merge($data, [
            'cacheEnabled' => $cacheStats['enabled'],
            'cacheStats' => $cacheStats,
            'pageUid' => $this->pageUid,
            'moduleName' => $this->moduleName,
        ]);
    }

}
