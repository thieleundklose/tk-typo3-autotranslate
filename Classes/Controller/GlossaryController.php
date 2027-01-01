<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Controller;

use Psr\Http\Message\ResponseInterface;
use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use ThieleUndKlose\Autotranslate\Service\GlossaryEntryEditor;
use ThieleUndKlose\Autotranslate\Service\GlossaryPermissions;
use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;
use ThieleUndKlose\Autotranslate\Translation\GlossaryMode;
use ThieleUndKlose\Autotranslate\Translation\TerminologyResolver;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderFactory;
use ThieleUndKlose\Autotranslate\Utility\TranslationHelper;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Imaging\Icon;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;

final class GlossaryController extends ActionController
{
    private const LABELS = 'LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf:';
    private const SYNC_CONFIRMATION = 'autotranslateGlossarySync';

    private TerminologyRepository $repository;
    private ManagedGlossaryService $glossaries;
    private SiteFinder $siteFinder;
    private DeepLTerminologyStore $deepL;
    private GlossaryEntryEditor $entryEditor;

    public function __construct(
        TerminologyRepository $repository,
        ManagedGlossaryService $glossaries,
        SiteFinder $siteFinder,
        DeepLTerminologyStore $deepL,
        GlossaryEntryEditor $entryEditor
    ) {
        $this->repository = $repository;
        $this->glossaries = $glossaries;
        $this->siteFinder = $siteFinder;
        $this->deepL = $deepL;
        $this->entryEditor = $entryEditor;
    }

    public function indexAction(): ResponseInterface
    {
        $parameters = $this->request->getQueryParams();
        $pageId = (int)($parameters['id'] ?? 0);
        $user = $GLOBALS['BE_USER'];
        $variables = ['pageId' => $pageId];
        if ($pageId < 1 || !GlossaryPermissions::canReadPage($user, $pageId) || (int)$user->workspace !== 0
            || !$user->check('tables_select', TerminologyRepository::GLOSSARY)) {
            return $this->renderModule($variables);
        }

        $site = null;
        try {
            $site = $this->siteFinder->getSiteByPageId($pageId);
        } catch (SiteNotFoundException $error) {
            // A central glossary can be stored outside the site trees.
        }

        $globalIds = TerminologyRepository::glossaryIds($site === null ? null : ($site->getConfiguration()['autotranslateGlobalGlossaries'] ?? null));
        $targets = array_filter($this->repository->glossaries([$pageId], $globalIds), function (array $row) use ($pageId, $user): bool {
            return ((int)$row['pid'] === $pageId || !empty($row['is_global'])) && GlossaryPermissions::canReadPage($user, (int)$row['pid']);
        });
        $canWrite = $user->check('tables_modify', TerminologyRepository::ENTRY);
        $editor = $user->isAdmin() ? null : $user;
        $canPublish = GlossaryPermissions::allows($user, GlossaryPermissions::PUBLISH);
        $usesDeepL = !TranslationProviderFactory::usesCustomProvider();
        $canSynchronize = $site !== null && $usesDeepL && GlossaryPermissions::allows($user, GlossaryPermissions::SYNCHRONIZE);
        $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);
        $variables['glossaries'] = $targets;
        if ($site !== null) {
            $configuration = $site->getConfiguration();
            $variables['mode'] = ManagedGlossaryService::mode($configuration);
            $variables['nativeMode'] = $variables['mode'] === GlossaryMode::NATIVE;
            $variables['modeLabel'] = 'mode.' . $variables['mode'];
            if ($variables['mode'] === GlossaryMode::OFF && $usesDeepL && GlossaryMode::allowsSiteGlossaries($configuration)) {
                foreach ($configuration['languages'] ?? [] as $language) {
                    if (DeepLTerminologyStore::selectedIds($language[DeepLTerminologyStore::SITE_LANGUAGE_FIELD] ?? null) !== []) {
                        $variables['modeLabel'] = 'siteSelection.label';
                        break;
                    }
                }
            }
        }
        $body = $this->request->getParsedBody() ?? [];
        $operation = $this->request->getMethod() === 'POST' ? (string)($body['operation'] ?? '') : '';
        $synchronizedCombination = null;
        $target = (int)($body['target'] ?? 0);
        $selectedId = isset($targets[$target]) ? $target : (int)($parameters['glossary'] ?? 0);
        $selectedGlossary = ($targets[$selectedId] ?? reset($targets)) ?: null;
        $variables['selectedGlossary'] = $selectedGlossary;
        $canManage = $user->isAdmin() || ($selectedGlossary !== null && GlossaryPermissions::canManage($user, $selectedGlossary));
        $variables['canPublish'] = $canPublish && $canManage;
        $variables['showDeepL'] = $canSynchronize && $canManage;
        $variables['mayManageDeepLAccount'] = $user->isAdmin();
        $views = ['glossaries'];
        if ($canPublish || $canSynchronize) {
            $views[] = 'sync';
        }
        if ($site !== null && $user->check('tables_select', TerminologyRepository::ENTRY)) {
            $views[] = 'effective';
        }
        $variables['views'] = $views;
        $view = $parameters['glossaryView'] ?? 'glossaries';
        if (!in_array($view, $views, true)) {
            $view = 'glossaries';
        }
        $variables['selectionParams'] = ['id' => $pageId, 'glossaryView' => $view];
        if (!empty($parameters['targetLanguage']) && (!$target || $target === (int)($parameters['glossary'] ?? 0))) {
            $variables['selectionParams']['targetLanguage'] = (int)$parameters['targetLanguage'];
        }
        if ($selectedGlossary !== null) {
            $variables['selectionParams']['glossary'] = (int)$selectedGlossary['uid'];
        }
        if ($site !== null) {
            $source = $site->getDefaultLanguage()->toArray()['deeplSourceLang'] ?? null;
            $variables['siteSourceLocale'] = TerminologyResolver::siteLocale($site->getDefaultLanguage())
                ?: TerminologyResolver::language($source ?? '');
            if ($view === 'effective') {
                $this->loadEffectiveTerms($variables, $site, $source, (int)($body['targetLanguage'] ?? $parameters['targetLanguage'] ?? 0));
                return $this->renderModule($variables);
            }
        }
        if ($selectedGlossary !== null) {
            $variables['canReadTerms'] = $user->check('tables_select', TerminologyRepository::ENTRY);
            $variables['canEditTerms'] = $variables['canReadTerms'] && $canWrite && GlossaryPermissions::canWritePage($user, (int)$selectedGlossary['pid']);
        }
        try {
            if ($view === 'glossaries' && in_array($operation, ['term-save', 'term-visibility', 'term-delete'], true)) {
                if (!isset($targets[$target]) || empty($variables['canEditTerms'])) {
                    throw new \RuntimeException('Choose a glossary with writable entries.');
                }
                $entryId = filter_var($body['entry'] ?? null, FILTER_VALIDATE_INT);
                if ($entryId === false || $entryId < 0 || ($entryId === 0 && $operation !== 'term-save')) {
                    throw new \RuntimeException('Choose a valid glossary entry.');
                }
                $values = null;
                if ($operation === 'term-save') {
                    $values = [
                        'source_term' => is_string($body['source_term'] ?? null) ? $body['source_term'] : '',
                        'target_term' => is_string($body['target_term'] ?? null) ? $body['target_term'] : '',
                        'hidden' => (int)!empty($body['hidden']),
                    ];
                    $variables['termInput'] = $values + ['uid' => $entryId];
                } elseif ($operation === 'term-visibility') {
                    $values = ['hidden' => (int)!empty($body['hidden'])];
                }
                $this->entryEditor->save($targets[$target], $entryId, (string)($body['revision'] ?? ''), $values);
                unset($variables['termInput']);
                $variables['message'] = $GLOBALS['LANG']->sL(self::LABELS . 'terms.saved');
            }

            if ($view === 'sync' && in_array($operation, ['publish', 'deepl-sync', 'deepl-resume-replacement', 'deepl-restore-replacement'], true)) {
                if (!isset($targets[$target])) {
                    throw new \RuntimeException('Choose a glossary to publish.');
                }
                $result = $this->publishGlossary($operation, $target, $variables, $site, $body);
                $variables['message'] = $result['message'];
                $synchronizedCombination = $result['combination'] ?? null;
                $selectedGlossary = $variables['selectedGlossary'] = $this->repository->find($target);
            }
        } catch (\Exception $error) {
            $variables['error'] = $editor !== null && $view === 'sync'
                ? $GLOBALS['LANG']->sL(self::LABELS . 'permissions.operationFailed')
                : $this->operationError($error);
        }
        if ($selectedGlossary !== null && !empty($variables['canReadTerms'])) {
            try {
                $draft = $variables['draft'] = $this->entryEditor->draft($selectedGlossary);
                if ($variables['canEditTerms'] && $operation === 'term-select') {
                    $entry = $draft['entries'][(int)($body['editEntry'] ?? $body['removeEntry'] ?? 0)] ?? null;
                    if ($entry === null || !isset($targets[$target])) {
                        throw new \RuntimeException('Choose an entry from the selected glossary.');
                    }
                    $variables['termInput'] = $entry;
                    $variables['confirmRemoval'] = isset($body['removeEntry']);
                }
                if (!empty($variables['termInput']['uid']) && !isset($draft['entries'][(int)$variables['termInput']['uid']])) {
                    unset($variables['termInput']);
                }
            } catch (\Exception $error) {
                $variables['editorError'] = $this->operationError($error);
            }
        }
        if ($selectedGlossary !== null) {
            $variables['glossaries'][(int)$selectedGlossary['uid']] = $selectedGlossary;
            $published = is_array(json_decode((string)($selectedGlossary['published_terms'] ?? ''), true));
            $draftChanged = !empty($variables['draft']['changed']);
            $needsLocalPublication = !$published || $draftChanged || !isset($variables['draft']);
            $variables['showPublish'] = $variables['canPublish'] && $needsLocalPublication;
            if (($variables['canPublish'] || $variables['showDeepL']) && $usesDeepL) {
                try {
                    $apiKey = $site === null ? '' : (string)TranslationHelper::apiKey($site->getRootPageId())['key'];
                    $replacement = $apiKey === '' ? null : $this->deepL->pendingReplacement($apiKey, (int)$selectedGlossary['uid']);
                    $variables['deepLReplacementPending'] = $replacement !== null;
                    $variables['deepLCanRestore'] = $user->isAdmin() && !empty($replacement['original']);
                    $variables['deepLRestoring'] = $user->isAdmin() && !empty($replacement['restoring']);
                    $variables['deepLReplacementRejected'] = $user->isAdmin() && !empty($replacement['creationRejected']);
                    $status = $this->glossaries->deepLPublicationStatus((int)$selectedGlossary['uid'], $apiKey, $editor);
                    $syncPending = in_array('', array_column($status['combinations'], 'remoteId'), true);
                    $variables['deepLSyncPending'] = $published && $syncPending;
                    $variables['showPublish'] = $variables['canPublish'] && ($needsLocalPublication || $syncPending || $status['unboundOutsideComparison']);
                    $variables['deepLCombinations'] = $status['combinations'];
                    $variables['publication'] = $status['preview'];
                } catch (\Exception $error) {
                    if ($view === 'sync') {
                        $variables['error'] ??= $editor === null ? $this->operationError($error) : $GLOBALS['LANG']->sL(self::LABELS . 'permissions.scope');
                    }
                    if ($editor !== null) {
                        $variables['showPublish'] = false;
                    }
                }
            }
        }
        if ($view === 'sync' && empty($variables['deepLReplacementPending'])) {
            try {
                if ($variables['showDeepL']) {
                    $apiKey = (string)TranslationHelper::apiKey($site->getRootPageId())['key'];
                    $compare = $operation === 'deepl-compare' ? $body : [];
                    if ($synchronizedCombination !== null) {
                        $remoteId = $variables['deepLCombinations'][$synchronizedCombination]['remoteId'] ?? '';
                        if ($remoteId !== '') {
                            $compare = ['combination' => $synchronizedCombination, 'remote' => $remoteId];
                        }
                    }
                    if ($editor === null) {
                        $this->loadDeepLAccount($variables, $apiKey, $compare);
                    } else {
                        $this->loadScopedDeepL($variables, $apiKey, $compare, $editor);
                    }
                } elseif (!$usesDeepL && $variables['canPublish'] && $selectedGlossary !== null) {
                    $variables['publication'] = $this->glossaries->publish((int)$selectedGlossary['uid'], true, [], $editor);
                }
            } catch (\Exception $error) {
                $variables['error'] ??= $editor === null ? $this->operationError($error) : $GLOBALS['LANG']->sL(self::LABELS . 'permissions.scope');
                if ($editor !== null && !$usesDeepL) {
                    $variables['showPublish'] = false;
                }
            }
        }
        if ($view === 'sync' && $editor !== null && !$canManage) {
            $variables['error'] ??= $GLOBALS['LANG']->sL(self::LABELS . 'permissions.scope');
        }
        foreach ($variables['glossaries'] as $id => $glossary) {
            $published = $glossary['published_terms'] ?? '';
            $status = 'draft';
            if ($id === (int)($selectedGlossary['uid'] ?? 0) && !empty($variables['draft']['changed'])) {
                $status = 'changed';
            } elseif ($id === (int)($selectedGlossary['uid'] ?? 0) && !empty($variables['deepLSyncPending'])) {
                $status = 'deepLSyncPending';
            } elseif ($published !== '') {
                $status = empty(json_decode($published, true)) ? 'emptyPublished' : 'published';
            }
            $variables['glossaries'][$id]['statusLabel'] = self::LABELS . 'terms.' . $status;
        }
        if ($view === 'glossaries') {
            if ($user->check('tables_modify', TerminologyRepository::GLOSSARY) && GlossaryPermissions::canWritePage($user, $pageId)) {
                $variables['newGlossary'] = (string)$uriBuilder->buildUriFromRoute('record_edit', [
                    'edit' => [TerminologyRepository::GLOSSARY => [$pageId => 'new']],
                    'returnUrl' => (string)$uriBuilder->buildUriFromRoute($this->moduleRoute(), $variables['selectionParams']),
                ]);
            }
            if ($selectedGlossary !== null) {
                $canWriteStorage = GlossaryPermissions::canWritePage($user, (int)$selectedGlossary['pid']);
                if ($canWriteStorage && $user->check('tables_modify', TerminologyRepository::GLOSSARY)) {
                    $variables['editGlossary'] = (string)$uriBuilder->buildUriFromRoute('record_edit', [
                        'edit' => [TerminologyRepository::GLOSSARY => [(int)$selectedGlossary['uid'] => 'edit']],
                        'returnUrl' => (string)$uriBuilder->buildUriFromRoute($this->moduleRoute(), $variables['selectionParams']),
                    ]);
                }
            }
        }
        if ($view === 'glossaries' && ($variables['canPublish'] || $variables['showDeepL']) && $selectedGlossary !== null) {
            $variables['syncPending'] = $variables['showPublish'] || !empty($variables['deepLReplacementPending']);
            $variables['syncUrl'] = (string)$uriBuilder->buildUriFromRoute(
                $this->moduleRoute(), ['glossaryView' => 'sync'] + $variables['selectionParams']
            );
        }
        return $this->renderModule($variables);
    }

    /** @return array{message: string, combination?: string} */
    private function publishGlossary(string $operation, int $target, array $variables, ?Site $site, array $body): array
    {
        $user = $GLOBALS['BE_USER'];
        $editor = $user->isAdmin() ? null : $user;
        if ($operation === 'publish') {
            if (!$variables['canPublish']) {
                throw new \RuntimeException($GLOBALS['LANG']->sL(self::LABELS . 'permissions.denied'));
            }
            $this->glossaries->publish($target, false, [], $editor);
            return ['message' => $GLOBALS['LANG']->sL(self::LABELS . 'terms.publicationComplete')];
        }
        if ($editor !== null && ($operation === 'deepl-resume-replacement' || $operation === 'deepl-restore-replacement')) {
            throw new \RuntimeException($GLOBALS['LANG']->sL(self::LABELS . 'permissions.denied'));
        }
        if (!$variables['showDeepL'] || $site === null) {
            throw new \RuntimeException('DeepL synchronization is unavailable for this site.');
        }
        $apiKey = (string)TranslationHelper::apiKey($site->getRootPageId())['key'];
        if ($operation === 'deepl-resume-replacement') {
            $this->glossaries->publish($target, false, ['apiKey' => $apiKey, 'resumeReplacement' => true]);
            return ['message' => $GLOBALS['LANG']->sL(self::LABELS . 'terms.replacementComplete')];
        }
        if ($operation === 'deepl-restore-replacement') {
            $this->glossaries->restoreDeepLGlossary($target, $apiKey);
            return ['message' => $GLOBALS['LANG']->sL(self::LABELS . 'terms.restorationComplete')];
        }
        $confirmation = $user->getSessionData(self::SYNC_CONFIRMATION);
        $user->setAndSaveSessionData(self::SYNC_CONFIRMATION, null);
        if (!is_array($confirmation) || $confirmation['target'] !== $target
            || $confirmation['page'] !== $variables['pageId'] || $confirmation['expires'] < time()
            || !hash_equals($confirmation['token'], (string)($body['confirmation'] ?? ''))
        ) {
            throw new \RuntimeException('Review the DeepL comparison before confirming synchronization.');
        }
        $publication = $this->glossaries->publish($target, false, $confirmation + ['apiKey' => $apiKey], $editor);
        if (!empty($publication['restored'])) {
            return ['message' => $GLOBALS['LANG']->sL(self::LABELS . 'sync.restorationComplete')];
        }
        $label = 'terms.syncComplete';
        if (!$variables['canPublish']) {
            $label = 'sync.publishedComplete';
        } elseif (!empty($confirmation['replaceWebVision'])) {
            $label = 'terms.replacementComplete';
        }
        return [
            'message' => $GLOBALS['LANG']->sL(self::LABELS . $label),
            'combination' => $confirmation['combination'],
        ];
    }

    private function loadEffectiveTerms(array &$variables, Site $site, ?string $source, int $targetLanguageId): void
    {
        $pageId = $variables['pageId'];
        $selectedGlossary = $variables['selectedGlossary'];
        $user = $GLOBALS['BE_USER'];
        $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);
        $languages = [];
        foreach ($site->getConfiguration()['languages'] ?? [] as $language) {
            $id = (int)$language['languageId'];
            if ($id > 0 && $user->checkLanguageAccess($id) && !empty($language['enabled']) && !empty($language['deeplTargetLang'])) {
                $language['localeCode'] = TerminologyResolver::siteLocale($site->getLanguageById($id));
                $languages[$id] = $language;
            }
        }
        $selectedLanguage = $languages[$targetLanguageId] ?? null;
        if ($selectedLanguage === null && !empty($selectedGlossary['target_language'])) {
            foreach ($languages as $language) {
                if (TerminologyResolver::specificity($selectedGlossary['target_language'], $language['localeCode']) >= 0) {
                    $selectedLanguage = $language;
                    break;
                }
            }
        }
        $selectedLanguage ??= reset($languages) ?: null;
        $variables['languages'] = $languages;
        $variables['selectedLanguage'] = $selectedLanguage;
        if ($selectedLanguage !== null) {
            $variables['selectionParams']['targetLanguage'] = (int)$selectedLanguage['languageId'];
            try {
                $effective = $this->glossaries->effectiveTerms(
                    $site, $pageId, (int)$selectedLanguage['languageId'], $source, $selectedLanguage['deeplTargetLang']
                );
                $glossaryIds = array_values(array_unique(array_column($effective, 'glossary')));
                $rows = $this->repository->glossaries([], $glossaryIds);
                $references = TerminologyRepository::glossaryIds($this->repository->references([$pageId])[$pageId] ?? null);
                $metadata = [];
                $returnUrl = (string)$uriBuilder->buildUriFromRoute($this->moduleRoute(), $variables['selectionParams']);
                foreach ($rows as $glossaryId => $row) {
                    $storagePageId = (int)$row['pid'];
                    if (!GlossaryPermissions::canReadPage($user, $storagePageId)) {
                        continue;
                    }
                    $local = $storagePageId === $pageId || in_array($glossaryId, $references, true);
                    $origin = !empty($row['is_global']) ? 'global' : ($local ? 'local' : 'inherited');
                    $metadata[$glossaryId] = [
                        'pageId' => $storagePageId,
                        'origin' => $origin,
                        'color' => ['global' => 'secondary', 'local' => 'success', 'inherited' => 'info'][$origin],
                    ];
                    if ($storagePageId > 0 && GlossaryPermissions::canReadPage($user, $storagePageId)) {
                        $metadata[$glossaryId]['pageUrl'] = (string)$uriBuilder->buildUriFromRoute($this->moduleRoute(), [
                            'id' => $storagePageId,
                            'glossary' => (int)$glossaryId,
                        ]);
                    }
                    if ($user->check('tables_modify', TerminologyRepository::GLOSSARY) && GlossaryPermissions::canWritePage($user, $storagePageId)) {
                        $metadata[$glossaryId]['editUrl'] = (string)$uriBuilder->buildUriFromRoute('record_edit', [
                            'edit' => [TerminologyRepository::GLOSSARY => [$glossaryId => 'edit']],
                            'returnUrl' => $returnUrl,
                        ]);
                    }
                }
                $visible = array_filter($effective, static fn (array $term): bool => isset($metadata[$term['glossary']]));
                $variables['effectivePartial'] = count($visible) !== count($effective);
                $variables['effective'] = array_map(
                    static fn (array $term): array => $term + $metadata[$term['glossary']],
                    $visible
                );
            } catch (\Exception $error) {
                $variables['termsError'] = $user->isAdmin() ? $this->operationError($error) : $GLOBALS['LANG']->sL(self::LABELS . 'terms.effectiveUnavailable');
            }
        }
    }

    private function operationError(\Exception $error): string
    {
        return $error instanceof \RuntimeException && !$error instanceof \Doctrine\DBAL\Exception
            ? $error->getMessage()
            : 'The glossary operation failed. Check the TYPO3 log and the database schema.';
    }

    private function loadScopedDeepL(array &$variables, string $apiKey, array $body, BackendUserAuthentication $editor): void
    {
        $variables['showScopedDeepL'] = true;
        $variables['deepLTarget'] = (int)($variables['selectedGlossary']['uid'] ?? 0);
        $variables['deepLCombinations'] = array_filter(
            $variables['deepLCombinations'] ?? [],
            static fn (array $combination): bool => $combination['scopedRemoteId'] !== ''
        );
        $key = $body === [] ? (string)array_key_first($variables['deepLCombinations']) : (string)($body['combination'] ?? '');
        if (!isset($variables['deepLCombinations'][$key])) {
            return;
        }
        $comparison = $this->glossaries->compareScopedDeepL($variables['deepLTarget'], $apiKey, $key, $editor);
        $variables['selectedCombination'] = $key;
        if ($comparison === null) {
            $variables['deepLRemoteMissing'] = true;
            $variables['showPublish'] = $variables['canPublish'];
            return;
        }
        $variables['deepLComparison'] = $comparison;
        if ($comparison['blocked'] === '' && (!$comparison['matches'] || !empty($variables['showPublish']))) {
            $this->confirmSynchronization($variables, $key, $comparison['remoteId'], $comparison);
        }
    }

    private function loadDeepLAccount(array &$variables, string $apiKey, array $body): void
    {
        $target = (int)($variables['selectedGlossary']['uid'] ?? 0);
        $variables['deepLAccount'] = $this->deepL->inventory($apiKey);
        $variables['deepLCount'] = count($variables['deepLAccount']);
        $variables['showDeepLAccount'] = true;
        $variables['deepLTarget'] = $target;
        $variables['deepLCombinations'] ??= [];
        foreach ($variables['deepLCombinations'] as &$dictionary) {
            if ($dictionary['remoteId'] !== '' && !isset($variables['deepLAccount'][$dictionary['remoteId']])) {
                $dictionary['remoteId'] = '';
                $variables['deepLRemoteMissing'] = true;
                $variables['deepLSyncPending'] = true;
                $variables['showPublish'] = true;
            }
        }
        unset($dictionary);
        $id = (string)($body['remote'] ?? '');
        $combination = (string)($body['combination'] ?? '');
        if ($body === [] && count($variables['deepLCombinations']) === 1) {
            $combination = array_key_first($variables['deepLCombinations']);
            $id = $variables['deepLCombinations'][$combination]['remoteId'];
            if ($id === '' && count($variables['deepLAccount']) === 1) {
                $id = array_key_first($variables['deepLAccount']);
            }
        }
        if ($body !== [] || isset($variables['deepLAccount'][$id])) {
            if (!isset($variables['deepLAccount'][$id], $variables['deepLCombinations'][$combination])) {
                throw new \RuntimeException('Choose an effective language pair and a glossary from this DeepL account.');
            }
            $glossary = $variables['deepLAccount'][$id];
            $comparison = $this->glossaries->compareDeepL($target, $apiKey, $combination, $glossary);
            $variables['deepLComparison'] = $comparison;
            $alreadyLinked = $comparison['matches'] && !$comparison['replaceWebVision']
                && $variables['deepLCombinations'][$combination]['remoteId'] === $id;
            $variables['selectedCombination'] = $combination;
            $variables['selectedRemote'] = $id;
            if ($comparison['blocked'] === '' && (!$alreadyLinked || !empty($variables['showPublish']))) {
                $this->confirmSynchronization($variables, $combination, $id, $comparison);
            }
        }
    }

    private function confirmSynchronization(array &$variables, string $combination, string $remoteId, array $comparison): void
    {
        $token = bin2hex(random_bytes(32));
        $GLOBALS['BE_USER']->setAndSaveSessionData(self::SYNC_CONFIRMATION, [
            'target' => $variables['deepLTarget'],
            'page' => $variables['pageId'],
            'combination' => $combination,
            'remoteId' => $remoteId,
            'fingerprint' => $comparison['fingerprint'],
            'replaceWebVision' => $comparison['replaceWebVision'],
            'expires' => time() + 900,
            'token' => $token,
        ]);
        $variables['deepLConfirmation'] = $token;
    }

    private function renderModule(array $variables): ResponseInterface
    {
        $variables['viewName'] = $variables['selectionParams']['glossaryView'] ?? 'glossaries';
        $arguments = $variables['selectionParams'] ?? ['id' => $variables['pageId']];
        if ((new Typo3Version())->getMajorVersion() >= 12) {
            $module = GeneralUtility::makeInstance(ModuleTemplateFactory::class)->create($this->request);
            $this->configureHeader($module, $arguments, $variables['views'] ?? []);
            return $module->assignMultiple($variables)->renderResponse('Glossary');
        }
        $this->view->assignMultiple($variables);
        $module = GeneralUtility::makeInstance(ModuleTemplate::class);
        $moduleView = $module->getView();
        $moduleView->setPartialRootPaths(array_merge(
            $moduleView->getPartialRootPaths(),
            ['EXT:autotranslate/Resources/Private/Legacy/Partials']
        ));
        $module->getPageRenderer()->loadRequireJsModule('TYPO3/CMS/Autotranslate/GlossaryHelpLegacy');
        $this->configureHeader($module, $arguments, $variables['views'] ?? []);
        $module->setContent($this->view->render());
        return $this->htmlResponse($module->renderContent());
    }

    private function moduleRoute(): string
    {
        return (new Typo3Version())->getMajorVersion() >= 12 ? 'web_autotranslate_glossary' : 'web_AutotranslateGlossary';
    }

    private function configureHeader(ModuleTemplate $module, array $arguments, array $views): void
    {
        $route = $this->moduleRoute();
        $pageId = $arguments['id'];
        $lang = $GLOBALS['LANG'];
        $title = $lang->sL(self::LABELS . 'mlang_labels_tablabel');
        $module->setModuleId($route);
        $header = $module->getDocHeaderComponent();
        $page = BackendUtility::readPageAccess($pageId, $GLOBALS['BE_USER']->getPagePermsClause(Permission::PAGE_SHOW));
        if ($page) {
            $header->setMetaInformation($page);
        } else {
            $arguments = [];
        }
        $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);
        if ($page && count($views) > 1) {
            $registry = $header->getMenuRegistry();
            $menu = $registry->makeMenu()->setIdentifier('autotranslateGlossaryView')->setLabel($lang->sL(self::LABELS . 'view.label'));
            foreach ($views as $view) {
                $active = $view === $arguments['glossaryView'];
                $label = $lang->sL(self::LABELS . 'view.' . $view);
                $menu->addMenuItem($menu->makeMenuItem()
                    ->setTitle($label)
                    ->setActive($active)
                    ->setHref((string)$uriBuilder->buildUriFromRoute($route, ['glossaryView' => $view] + $arguments))
                );
                if ($active && $view !== 'glossaries') {
                    $title .= ' · ' . $label;
                }
            }
            $registry->addMenu($menu);
        }
        $module->setTitle($title);
        $buttons = $header->getButtonBar();
        $iconFactory = GeneralUtility::makeInstance(IconFactory::class);
        $buttons->addButton(
            $buttons->makeLinkButton()
                ->setHref((string)$uriBuilder->buildUriFromRoute($route, $arguments))
                ->setTitle($lang->sL('LLL:EXT:core/Resources/Private/Language/locallang_core.xlf:labels.reload'))
                ->setIcon($iconFactory->getIcon('actions-refresh', class_exists(IconSize::class) ? IconSize::SMALL : Icon::SIZE_SMALL)),
            ButtonBar::BUTTON_POSITION_RIGHT
        );
        $pageTitle = (string)($page['title'] ?? '');
        $buttons->addButton(
            $buttons->makeShortcutButton()
                ->setRouteIdentifier($route)
                ->setArguments($arguments)
                ->setDisplayName($pageTitle !== '' ? $title . ' · ' . $pageTitle : $title)
                ->setCopyUrlToClipboard(true),
            ButtonBar::BUTTON_POSITION_RIGHT
        );
    }
}
