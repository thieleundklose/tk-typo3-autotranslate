<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Service;

use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use ThieleUndKlose\Autotranslate\Translation\DeepLTranslationProvider;
use ThieleUndKlose\Autotranslate\Translation\GlossaryMode;
use ThieleUndKlose\Autotranslate\Translation\Terminology;
use ThieleUndKlose\Autotranslate\Translation\TerminologyResolver;
use ThieleUndKlose\Autotranslate\Translation\TerminologyScopedProvider;
use ThieleUndKlose\Autotranslate\Translation\TerminologyTranslationProviderInterface;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderFactory;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;
use ThieleUndKlose\Autotranslate\Utility\TranslationHelper;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\RootlineUtility;

final class ManagedGlossaryService
{
    private const PUBLICATION_LOCK = 'autotranslate-terminology-publish';
    private TerminologyRepository $repository;
    private SiteFinder $siteFinder;
    private LockFactory $lockFactory;
    private DeepLTerminologyStore $deepL;

    public function __construct(
        TerminologyRepository $repository, SiteFinder $siteFinder, LockFactory $lockFactory, DeepLTerminologyStore $deepL
    )
    {
        $this->repository = $repository;
        $this->siteFinder = $siteFinder;
        $this->lockFactory = $lockFactory;
        $this->deepL = $deepL;
    }

    public static function mode(array $configuration): string
    {
        return GlossaryMode::resolve($configuration, ExtensionManagementUtility::isLoaded('deepltranslate_glossary'));
    }

    public function scopeProvider(
        TranslationProviderInterface $provider,
        int $pageId,
        int $targetLanguageId,
        ?string $sourceLanguage,
        string $targetLanguage
    ): TranslationProviderInterface {
        $terminology = $this->effectiveTerminology($pageId, $targetLanguageId, $sourceLanguage, $targetLanguage);
        return $terminology === null ? $provider : new TerminologyScopedProvider($this->requireAdapter($provider), $terminology);
    }

    public function effectiveTerminology(
        int $pageId, int $targetLanguageId, ?string $sourceLanguage, string $targetLanguage
    ): ?Terminology {
        $site = $this->siteFinder->getSiteByPageId($pageId);
        $entries = $this->effectiveTerms($site, $pageId, $targetLanguageId, $sourceLanguage, $targetLanguage);
        return $entries === [] ? null : $this->terminology($sourceLanguage, $targetLanguage, $entries);
    }

    public function effectiveTerms(
        Site $site,
        int $pageId,
        int $targetLanguageId,
        ?string $sourceLanguage,
        string $targetLanguage
    ): array {
        return $this->merge($site, $this->layers($site, $pageId), $targetLanguageId, $sourceLanguage, $targetLanguage);
    }

    /** @return array{scopes: int, combinations: int, entries: int} */
    public function publish(
        int $glossaryId,
        bool $dryRun = false,
        array $synchronization = [],
        ?BackendUserAuthentication $editor = null
    ): array {
        $lock = $this->lockFactory->createLocker(self::PUBLICATION_LOCK);
        if (!$lock->acquire()) {
            throw new \RuntimeException('Another glossary publication is running.');
        }
        try {
            $resumeReplacement = !$dryRun && !empty($synchronization['resumeReplacement']);
            $publishedOnly = $editor !== null && $synchronization !== []
                && !GlossaryPermissions::allows($editor, GlossaryPermissions::PUBLISH);
            if ($editor !== null) {
                $permission = $synchronization === [] ? GlossaryPermissions::PUBLISH : GlossaryPermissions::SYNCHRONIZE;
                $this->assertGlossaryPermission($editor, $glossaryId, $permission);
                if ($resumeReplacement || !empty($synchronization['replaceWebVision'])) {
                    throw new \RuntimeException('Only administrators can replace a WebVision glossary.');
                }
            }
            [$terms, $inferredLanguagePair, $published] = $this->publicationTerms($glossaryId, $publishedOnly);
            $plan = $this->publicationPlan($glossaryId, $terms, $published, $synchronization !== []);
            if ($editor !== null) {
                $this->assertPlanPermission($editor, $plan);
            }
            if ($resumeReplacement) {
                $synchronization['combination'] = $this->deepL->resumeReplacement(
                    $synchronization['apiKey'], $glossaryId, $plan['combinations']
                );
            }
            if (!$dryRun) {
                if ($resumeReplacement && !isset($plan['combinations'][$synchronization['combination']])) {
                    $this->deepL->forgetReplacement($synchronization['apiKey'], $glossaryId);
                    throw new \RuntimeException('DeepL replacement completed. The draft has changed. Compare the current entries before publishing.');
                }
                if ($synchronization !== [] && !$resumeReplacement) {
                    if ($this->deepL->pendingReplacement($synchronization['apiKey'], $glossaryId) !== null) {
                        throw new \RuntimeException('Finish the pending DeepL replacement first.');
                    }
                    $this->reviewSynchronization($glossaryId, $published, $plan, $synchronization, $editor);
                }
                foreach (($publishedOnly ? [] : $plan['combinations']) as $key => [$provider, $terminology, $profileKey]) {
                    if ($key !== ($synchronization['combination'] ?? '')) {
                        if ($provider instanceof DeepLTranslationProvider
                            && !($resumeReplacement && $profileKey === $synchronization['apiKey'])
                            && $this->deepL->pendingReplacement($profileKey, $glossaryId) !== null
                        ) {
                            throw new \RuntimeException('Finish the pending DeepL replacement first.');
                        }
                        $provider->prepareTerminology($terminology);
                    }
                }
                if ($synchronization !== [] && !$resumeReplacement) {
                    [$glossary, $comparison] = $this->reviewSynchronization($glossaryId, $published, $plan, $synchronization, $editor);
                    $apiKey = $synchronization['apiKey'];
                    $dictionary = $plan['combinations'][$synchronization['combination']][1];
                    if ($comparison['replaceWebVision']) {
                        $this->deepL->replaceWebVisionGlossary($apiKey, $glossaryId, $glossary, $dictionary, $comparison);
                    } else {
                        $this->deepL->synchronize($apiKey, $glossary, $dictionary, $comparison);
                    }
                }
                if (!$publishedOnly) {
                    $this->repository->publish($glossaryId, $terms, $inferredLanguagePair);
                }
                if ($resumeReplacement || !empty($comparison['replaceWebVision'])) {
                    $this->deepL->forgetReplacement($synchronization['apiKey'], $glossaryId);
                }
            }
            return [
                'scopes' => $plan['scopes'],
                'combinations' => count($plan['combinations']),
                'entries' => count($terms),
            ];
        } finally {
            $lock->release();
        }
    }

    public function restoreDeepLGlossary(int $glossaryId, string $apiKey): void
    {
        $lock = $this->lockFactory->createLocker(self::PUBLICATION_LOCK);
        if (!$lock->acquire()) {
            throw new \RuntimeException('Another glossary publication is running.');
        }
        try {
            $this->deepL->restoreReplacement($apiKey, $glossaryId);
        } finally {
            $lock->release();
        }
    }

    public function deepLCombinations(int $glossaryId, string $apiKey): array
    {
        return $this->deepLPublicationStatus($glossaryId, $apiKey)['combinations'];
    }

    /** @return array{combinations: array, unboundOutsideComparison: bool, preview: array} */
    public function deepLPublicationStatus(
        int $glossaryId,
        string $apiKey,
        ?BackendUserAuthentication $editor = null
    ): array {
        $publishedOnly = $editor !== null && !GlossaryPermissions::allows($editor, GlossaryPermissions::PUBLISH);
        [$terms, , $published] = $this->publicationTerms($glossaryId, $publishedOnly);
        $plan = $this->publicationPlan($glossaryId, $terms, $published);
        $publishedPlan = null;
        if ($editor !== null) {
            $permission = $publishedOnly ? GlossaryPermissions::SYNCHRONIZE : GlossaryPermissions::PUBLISH;
            $this->assertGlossaryPermission($editor, $glossaryId, $permission);
            $this->assertPlanPermission($editor, $plan);
            if ($apiKey !== '' && GlossaryPermissions::allows($editor, GlossaryPermissions::SYNCHRONIZE)) {
                $publishedPlan = $this->publicationPlan($glossaryId, $published, $published, true);
            }
        }
        $combinations = [];
        $unboundOutsideComparison = false;
        foreach ($plan['combinations'] as $key => [$provider, $terminology, $profileKey]) {
            if (!$provider instanceof DeepLTranslationProvider) {
                continue;
            }
            $remoteId = $this->deepL->boundId($profileKey, $terminology);
            if ($apiKey === '' || $profileKey !== $apiKey) {
                $unboundOutsideComparison = $unboundOutsideComparison || $remoteId === '';
                continue;
            }
            $combinations[$key] = [
                'scopedRemoteId' => $publishedPlan !== null
                    ? $this->scopedRemoteId($editor, $apiKey, $plan, $publishedPlan, $key)
                    : '',
                'source' => TerminologyResolver::baseLanguage($terminology->sourceLanguage),
                'target' => TerminologyResolver::language($terminology->targetLanguage),
                'terms' => count($terminology->entries),
                'pages' => implode(', ', $plan['comparisonScopes'][$key]),
                'remoteId' => $remoteId,
            ];
        }
        return [
            'combinations' => $combinations,
            'unboundOutsideComparison' => $unboundOutsideComparison,
            'preview' => ['scopes' => $plan['scopes'], 'combinations' => count($plan['combinations']), 'entries' => count($terms)],
        ];
    }

    public function compareDeepL(int $glossaryId, string $apiKey, string $combination, array $glossary): array
    {
        [$terms, , $published] = $this->draft($glossaryId);
        return $this->compareWithPlan(
            $this->publicationPlan($glossaryId, $terms, $published, true), $apiKey, $combination, $glossary
        );
    }

    private function compareWithPlan(
        array $plan, string $apiKey, string $combination, array $glossary, bool $canReplaceWebVision = true
    ): array {
        [$provider, $terms, $profileKey] = $plan['combinations'][$combination] ?? [null, null, null];
        if (!$provider instanceof DeepLTranslationProvider || $profileKey !== $apiKey) {
            throw new \RuntimeException('Select an effective language pair for this DeepL account.');
        }
        $comparison = $this->deepL->compare($apiKey, $glossary, $terms);
        $comparison['replaceWebVision'] = $this->deepL->isLinkedToWebVision($glossary['glossary_id']);
        if ($comparison['blocked'] === '') {
            $comparison['blocked'] = $this->deepL->synchronizationBlock(
                $apiKey, $glossary['glossary_id'], $terms, $plan['active'], $comparison
            );
        }
        if ($comparison['replaceWebVision'] && $comparison['blocked'] === '') {
            $comparison['blocked'] = $canReplaceWebVision
                ? $this->deepL->replacementBlock($glossary['glossary_id'])
                : 'Only administrators can replace a WebVision glossary.';
        }
        return $comparison;
    }

    public function compareScopedDeepL(
        int $glossaryId,
        string $apiKey,
        string $combination,
        BackendUserAuthentication $editor
    ): ?array {
        $this->assertGlossaryPermission($editor, $glossaryId, GlossaryPermissions::SYNCHRONIZE);
        [$terms, , $published] = $this->publicationTerms($glossaryId, !GlossaryPermissions::allows($editor, GlossaryPermissions::PUBLISH));
        $plan = $this->publicationPlan($glossaryId, $terms, $published, true);
        $this->assertPlanPermission($editor, $plan);
        $remote = $this->scopedGlossary($glossaryId, $apiKey, $plan, $published, $combination, $editor);
        if ($remote === null) {
            return null;
        }
        return $this->compareWithPlan($plan, $apiKey, $combination, $remote, false) + ['remoteId' => $remote['glossary_id']];
    }

    private function reviewSynchronization(
        int $glossaryId,
        array $published,
        array $plan,
        array $selection,
        ?BackendUserAuthentication $editor
    ): array {
        ['apiKey' => $apiKey, 'combination' => $combination, 'remoteId' => $id, 'fingerprint' => $expected] = $selection;
        $glossary = $editor === null
            ? ($this->deepL->inventory($apiKey)[$id] ?? null)
            : $this->scopedGlossary($glossaryId, $apiKey, $plan, $published, $combination, $editor);
        if ($glossary === null || $glossary['glossary_id'] !== $id) {
            throw new \RuntimeException('The selected glossary is no longer available for synchronization.');
        }
        $comparison = $this->compareWithPlan($plan, $apiKey, $combination, $glossary, $editor === null);
        if ($editor !== null && $comparison['replaceWebVision']) {
            throw new \RuntimeException('Only administrators can replace a WebVision glossary.');
        }
        if (!hash_equals($expected, $comparison['fingerprint'])) {
            throw new \RuntimeException('The glossary changed since the comparison. Review the current entries before synchronizing.');
        }
        if ($comparison['replaceWebVision'] !== ($selection['replaceWebVision'] ?? false)) {
            throw new \RuntimeException('The WebVision link changed. Review the DeepL comparison again.');
        }
        if ($comparison['blocked'] !== '') {
            throw new \RuntimeException($comparison['blocked']);
        }
        return [$glossary, $comparison];
    }

    private function assertGlossaryPermission(BackendUserAuthentication $user, int $glossaryId, string $permission): void
    {
        $glossary = $this->repository->find($glossaryId);
        if ($glossary === null || !GlossaryPermissions::allows($user, $permission) || !GlossaryPermissions::canManage($user, $glossary)) {
            throw new \RuntimeException('This glossary operation is not permitted.');
        }
    }

    private function assertPlanPermission(BackendUserAuthentication $user, array $plan): void
    {
        $this->assertPageScope($user, $plan['affectedPages']);
        foreach (array_keys($plan['affectedLanguages']) as $languageId) {
            if (!$user->checkLanguageAccess($languageId)) {
                throw new \RuntimeException('An affected language is outside your publication scope.');
            }
        }
        foreach ($this->repository->glossaries([], array_keys($plan['contributingGlossaries'])) as $glossary) {
            if (!GlossaryPermissions::canReadPage($user, (int)$glossary['pid'])) {
                throw new \RuntimeException('An effective glossary is outside your publication scope.');
            }
        }
    }

    /** Changing the placement or visibility of a published record changes the terms in use. */
    public function assertPublishedGlossaryChange(BackendUserAuthentication $user, array $current, array $proposed): void
    {
        if ($user->isAdmin() || empty($current['published_terms']) || $current['published_terms'] === '[]') {
            return;
        }
        if (!GlossaryPermissions::allows($user, GlossaryPermissions::PUBLISH)
            || !GlossaryPermissions::canManage($user, $current)
            || !GlossaryPermissions::canManage($user, $proposed)
        ) {
            throw new \RuntimeException('Changing a published glossary requires publication rights.');
        }
        $published = json_decode($current['published_terms'], true, 512, JSON_THROW_ON_ERROR);
        $pairs = TerminologyResolver::legacyPairs($published);
        $references = $this->repository->pagesReferencingGlossary((int)$current['uid']);
        $affected = [];
        foreach ([$current, $proposed] as $glossary) {
            $anchors = $references;
            $storagePageId = (int)$glossary['pid'];
            $isGlobal = !empty($glossary['is_global']);
            if ($isGlobal) {
                foreach ($this->siteFinder->getAllSites() as $site) {
                    $ids = TerminologyRepository::glossaryIds($site->getConfiguration()['autotranslateGlobalGlossaries'] ?? null);
                    if (in_array((int)$glossary['uid'], $ids, true)) {
                        $anchors[] = $site->getRootPageId();
                    }
                }
            } elseif ($storagePageId > 0) {
                $anchors[] = $storagePageId;
            }

            foreach (array_unique($anchors) as $pageId) {
                try {
                    $site = $this->siteFinder->getSiteByPageId($pageId);
                } catch (SiteNotFoundException $error) {
                    continue;
                }
                if (!$isGlobal && !$this->belongsToSite($storagePageId, $site)) {
                    continue;
                }
                $configuration = $site->getConfiguration();
                $source = $site->getDefaultLanguage()->toArray()['deeplSourceLang'] ?? null;
                foreach ($configuration['languages'] ?? [] as $language) {
                    $languageId = (int)$language['languageId'];
                    $target = $language['deeplTargetLang'] ?? '';
                    if ($languageId === 0 || empty($language['enabled']) || $target === '') {
                        continue;
                    }
                    [$sourceLocale, $targetLocale] = $this->sitePair($site, $languageId, $source, $target);
                    if ($this->matchesPair($pairs, $sourceLocale, $targetLocale)) {
                        if (!$user->checkLanguageAccess($languageId)) {
                            throw new \RuntimeException('An affected language is outside your publication scope.');
                        }
                        $affected[$pageId] = $site->getRootPageId();
                    }
                }
            }
        }
        $this->assertPageScope($user, $affected);
    }

    public function preparePublishedGlossaryChange(array $current, array $proposed): void
    {
        if (empty($current['published_terms']) || $current['published_terms'] === '[]' || TranslationProviderFactory::usesCustomProvider()) {
            return;
        }
        $lock = $this->lockFactory->createLocker(self::PUBLICATION_LOCK);
        if (!$lock->acquire()) {
            throw new \RuntimeException('Another glossary publication is running.');
        }
        try {
            $pageIds = array_merge($this->repository->scopePages(), [(int)$current['pid'], (int)$proposed['pid']]);
            foreach ($this->siteFinder->getAllSites() as $site) {
                $pageIds[] = $site->getRootPageId();
            }
            foreach (array_unique(array_filter($pageIds)) as $pageId) {
                try {
                    $site = $this->siteFinder->getSiteByPageId($pageId);
                } catch (SiteNotFoundException $error) {
                    continue;
                }
                $configuration = $site->getConfiguration();
                if (self::mode($configuration) !== GlossaryMode::NATIVE) {
                    continue;
                }
                $before = $this->layers($site, $pageId);
                $after = $this->layers($site, $pageId, [], $proposed);
                if ($before === $after || !array_filter($after)) {
                    continue;
                }
                $source = $site->getDefaultLanguage()->toArray()['deeplSourceLang'] ?? null;
                $apiKey = (string)TranslationHelper::apiKey($site->getRootPageId())['key'];
                if ($source === null || $source === '' || $apiKey === '') {
                    continue;
                }
                foreach ($configuration['languages'] ?? [] as $language) {
                    $languageId = (int)$language['languageId'];
                    $target = $language['deeplTargetLang'] ?? '';
                    if ($languageId === 0 || empty($language['enabled']) || $target === '') {
                        continue;
                    }
                    $entries = $this->merge($site, $after, $languageId, $source, $target);
                    if ($entries === [] || $entries === $this->merge($site, $before, $languageId, $source, $target)) {
                        continue;
                    }
                    $terminology = $this->terminology($source, $target, $entries);
                    if ($this->deepL->boundId($apiKey, $terminology) !== '') {
                        continue;
                    }
                    try {
                        $this->deepL->prepare($apiKey, $terminology);
                    } catch (\RuntimeException | \JsonException $error) {
                        throw new \RuntimeException(sprintf(
                            'DeepL could not prepare the remaining terminology for %s → %s on page %d. %s',
                            $source, $target, $pageId, $error->getMessage()
                        ), 0, $error);
                    }
                }
            }
        } finally {
            $lock->release();
        }
    }

    /** @param array<int, int> $anchors Affected starting pages and their site roots. */
    private function assertPageScope(BackendUserAuthentication $user, array $anchors): void
    {
        if ($anchors === []) {
            return;
        }
        foreach (array_unique(array_merge(array_keys($anchors), array_values($anchors))) as $pageId) {
            if (!GlossaryPermissions::canWritePage($user, $pageId)) {
                throw new \RuntimeException('An affected site or page is outside your publication scope.');
            }
        }
        $siteRoots = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $siteRoots[$site->getRootPageId()] = true;
        }

        // Every descendant of an authorized anchor is in the same DB mount. Its page permissions may differ.
        // Another site root starts its own inheritance tree and is only visited if it has its own affected anchor.
        $frontier = array_keys($anchors);
        $seen = array_fill_keys($frontier, true);
        $permissions = Permission::PAGE_SHOW | Permission::CONTENT_EDIT;
        while ($frontier !== []) {
            $next = [];
            foreach ($this->repository->childPages($frontier) as $page) {
                $pageId = (int)$page['uid'];
                if (isset($seen[$pageId]) || isset($siteRoots[$pageId])) {
                    continue;
                }
                if (!$user->doesUserHaveAccess($page, $permissions)) {
                    throw new \RuntimeException('An affected site or page is outside your publication scope.');
                }
                $seen[$pageId] = true;
                $next[] = $pageId;
            }
            $frontier = $next;
        }
    }

    private function scopedGlossary(
        int $glossaryId,
        string $apiKey,
        array $plan,
        array $published,
        string $combination,
        BackendUserAuthentication $editor
    ): ?array {
        $publishedPlan = $this->publicationPlan($glossaryId, $published, $published, true);
        $id = $this->scopedRemoteId($editor, $apiKey, $plan, $publishedPlan, $combination);
        return $id === '' ? null : $this->deepL->glossary($apiKey, $id);
    }

    private function scopedRemoteId(
        BackendUserAuthentication $editor,
        string $apiKey,
        array $plan,
        array $publishedPlan,
        string $combination
    ): string {
        [$provider, $terms, $profileKey] = $plan['combinations'][$combination] ?? [null, null, null];
        if (!$provider instanceof DeepLTranslationProvider || $apiKey === '' || $profileKey !== $apiKey) {
            return '';
        }
        $contexts = $plan['comparisonContexts'][$combination];
        $binding = null;
        $glossaryIds = [];
        foreach (array_keys($contexts) as $key) {
            $previous = $publishedPlan['activeContexts'][$key] ?? null;
            if ($previous === null || $previous['apiKey'] !== $apiKey || !$this->samePair($previous['terms'], $terms)) {
                return '';
            }
            $previousBinding = $this->deepL->boundDictionary($apiKey, $previous['terms']);
            if ($previousBinding === null || ($binding !== null && $binding !== $previousBinding)) {
                return '';
            }
            $glossaryIds = array_merge($glossaryIds, $previous['glossaries']);
            $binding = $previousBinding;
        }
        foreach ($this->repository->glossaries([], array_values(array_unique($glossaryIds))) as $glossary) {
            if (!GlossaryPermissions::canReadPage($editor, (int)$glossary['pid'])) {
                return '';
            }
        }
        if ($binding === null || $this->deepL->isLinkedToWebVision($binding['remote_id'])
            || $this->hasDirectUseOutsideScope($binding, $contexts)) {
            return '';
        }
        // A shared dictionary can affect contexts outside the selected glossary and site.
        foreach (array_diff_key($publishedPlan['activeContexts'], $contexts) as $other) {
            $otherTerms = $other['terms'];
            if (TerminologyResolver::baseLanguage($otherTerms->sourceLanguage) === $binding['source_lang']
                && TerminologyResolver::specificity($binding['target_lang'], TerminologyResolver::language($otherTerms->targetLanguage)) >= 0
                && $this->deepL->boundDictionary($other['apiKey'], $otherTerms) === $binding) {
                return '';
            }
        }
        return $binding['remote_id'];
    }

    private function hasDirectUseOutsideScope(array $binding, array $contexts): bool
    {
        foreach ($this->siteFinder->getAllSites(false) as $site) {
            $configuration = $site->getConfiguration();
            $source = (string)($site->getDefaultLanguage()->toArray()['deeplSourceLang'] ?? '');
            if (!GlossaryMode::allowsSiteGlossaries($configuration)
                || TerminologyResolver::baseLanguage($source) !== $binding['source_lang']) {
                continue;
            }
            foreach ($configuration['languages'] ?? [] as $language) {
                $context = $site->getRootPageId() . ':' . (int)$language['languageId'];
                if (isset($contexts[$context]) || (int)$language['languageId'] === 0 || empty($language['enabled'])) {
                    continue;
                }
                $target = (string)($language['deeplTargetLang'] ?? '');
                if (TerminologyResolver::specificity($binding['target_lang'], TerminologyResolver::language($target)) >= 0
                    && in_array($binding['remote_id'], DeepLTerminologyStore::selectedIds($language[DeepLTerminologyStore::SITE_LANGUAGE_FIELD] ?? null), true)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function samePair(Terminology $first, Terminology $second): bool
    {
        return TerminologyResolver::baseLanguage($first->sourceLanguage) === TerminologyResolver::baseLanguage($second->sourceLanguage)
            && TerminologyResolver::language($first->targetLanguage) === TerminologyResolver::language($second->targetLanguage);
    }

    private function publicationTerms(int $glossaryId, bool $publishedOnly): array
    {
        if (!$publishedOnly) {
            return $this->draft($glossaryId);
        }
        $glossary = $this->repository->find($glossaryId);
        $terms = json_decode((string)($glossary['published_terms'] ?? ''), true);
        $terms = is_array($terms) ? $terms : [];
        return [$terms, [], $terms];
    }

    private function draft(int $glossaryId): array
    {
        $glossary = $this->repository->find($glossaryId);
        if ($glossary === null) {
            throw new \RuntimeException('Select a visible AutoTranslate glossary to publish.');
        }
        $entries = $this->repository->entries($glossaryId, true);
        $legacyPairs = TerminologyResolver::legacyPairs($entries);
        $inferredLanguagePair = [];
        $hasHeaderPair = !empty($glossary['source_language']) || !empty($glossary['target_language']);
        if (count($legacyPairs) > 1) {
            if ($hasHeaderPair) {
                throw new \RuntimeException('This glossary has legacy entries in multiple language pairs. Move them into separate glossaries before selecting one pair for all entries.');
            }
            // Keep published terminology editable until older mixed glossaries have been split.
            $pair = [];
        } elseif (!$hasHeaderPair && isset($legacyPairs[0])) {
            $pair = $inferredLanguagePair = $legacyPairs[0];
        } else {
            $pair = TerminologyResolver::languagePair($glossary);
        }
        $terms = array_values(array_map(
            static fn (array $entry): array => TerminologyResolver::entry($pair + $entry),
            array_filter($entries, static fn (array $entry): bool => empty($entry['hidden']))
        ));
        $this->validateEntries($terms);
        $published = empty($glossary['published_terms'])
            ? []
            : json_decode($glossary['published_terms'], true, 512, JSON_THROW_ON_ERROR);
        return [$terms, $inferredLanguagePair, $published];
    }

    private function publicationPlan(int $glossaryId, array $terms, array $published, bool $trackActive = false): array
    {
        $sites = $this->siteFinder->getAllSites();
        $pageIds = $this->repository->scopePages();
        foreach ($sites as $site) {
            $pageIds[] = $site->getRootPageId();
        }

        $activeScopes = 0;
        $active = [];
        $combinations = [];
        $comparisonScopes = [];
        $comparisonContexts = [];
        $activeContexts = [];
        $affectedPages = [];
        $affectedLanguages = [];
        $contributingGlossaries = [];
        $draftPairs = TerminologyResolver::legacyPairs($terms);
        $publishedPairs = TerminologyResolver::legacyPairs($published);
        $providers = [];
        $apiKeys = [];
        foreach (array_unique($pageIds) as $pageId) {
            try {
                $site = $this->siteFinder->getSiteByPageId($pageId);
            } catch (SiteNotFoundException $error) {
                continue;
            }
            $layers = $this->layers($site, $pageId, [$glossaryId => $terms]);
            $inScope = (bool)array_filter($layers, static fn (array $layer): bool => array_key_exists($glossaryId, $layer));
            if (!$inScope && !$trackActive) {
                continue;
            }
            $matchesPage = false;
            $configuration = $site->getConfiguration();
            $source = $site->getDefaultLanguage()->toArray()['deeplSourceLang'] ?? null;
            foreach ($configuration['languages'] ?? [] as $language) {
                $target = $language['deeplTargetLang'] ?? '';
                if ((int)$language['languageId'] === 0 || empty($language['enabled']) || $target === '') {
                    continue;
                }
                [$sourceLocale, $targetLocale] = $this->sitePair($site, (int)$language['languageId'], $source, $target);
                $matchesDraft = $inScope && $this->matchesPair($draftPairs, $sourceLocale, $targetLocale);
                // Removing a published pair can expose inherited terms that also need to be prepared.
                $affected = $matchesDraft || ($inScope && $this->matchesPair($publishedPairs, $sourceLocale, $targetLocale));
                if (!$affected && !$trackActive) {
                    continue;
                }
                if ($affected) {
                    $affectedPages[$pageId] = $site->getRootPageId();
                    $affectedLanguages[(int)$language['languageId']] = true;
                }
                $entries = TerminologyResolver::merge($layers, $sourceLocale, $targetLocale);
                if ($entries === []) {
                    continue;
                }
                // An unrelated site with no explicit source cannot use a DeepL dictionary.
                if (!$affected && empty($source)) {
                    continue;
                }
                $terminology = $this->terminology($source, $target, $entries);
                $siteId = $site->getIdentifier();
                $apiKey = $apiKeys[$siteId] ??= (string)TranslationHelper::apiKey($site->getRootPageId())['key'];
                $contextKey = $pageId . ':' . (int)$language['languageId'];
                if ($trackActive && $apiKey !== '') {
                    $activeContexts[$contextKey] = [
                        'apiKey' => $apiKey,
                        'terms' => $terminology,
                        'glossaries' => array_values(array_unique(array_column($entries, 'glossary'))),
                    ];
                    $active[$this->deepL->contextFingerprint($apiKey, $terminology)] = [$apiKey, $terminology];
                }
                if (!$affected) {
                    continue;
                }
                if (!isset($providers[$siteId])) {
                    $providers[$siteId] = $this->requireAdapter(TranslationProviderFactory::create($apiKey));
                }
                $provider = $providers[$siteId];
                $key = $provider instanceof DeepLTranslationProvider
                    ? $this->deepL->contextFingerprint($apiKey, $terminology)
                    : hash('sha256', serialize([get_class($provider), $provider->getCacheIdentifier(), $terminology->fingerprint()]));
                $combinations[$key] ??= [$provider, $terminology, $apiKey];
                $comparisonScopes[$key][$pageId] = $pageId;
                $comparisonContexts[$key][$contextKey] = true;
                foreach ($entries as $entry) {
                    $contributingGlossaries[$entry['glossary']] = true;
                }
                $matchesPage = $matchesPage || $matchesDraft;
            }
            $activeScopes += (int)$matchesPage;
        }
        return [
            'scopes' => $activeScopes,
            'combinations' => $combinations,
            'active' => $active,
            'comparisonScopes' => $comparisonScopes,
            'comparisonContexts' => $comparisonContexts,
            'activeContexts' => $activeContexts,
            'affectedPages' => $affectedPages,
            'affectedLanguages' => $affectedLanguages,
            'contributingGlossaries' => $contributingGlossaries,
        ];
    }

    private function matchesPair(array $pairs, string $source, string $target): bool
    {
        foreach ($pairs as $pair) {
            if (TerminologyResolver::specificity($pair['source_language'], $source) >= 0
                && TerminologyResolver::specificity($pair['target_language'], $target) >= 0
            ) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array<int, array>> */
    private function layers(Site $site, int $pageId, array $pending = [], array $placement = []): array
    {
        $parents = [];
        $root = $site->getRootPageId();
        $rootline = GeneralUtility::makeInstance(RootlineUtility::class, $pageId)->get();
        // Keying by UID makes the traversal independent of the array keys used by TYPO3.
        $rootline = array_column($rootline, null, 'uid');
        while (isset($rootline[$pageId])) {
            $parents[] = $pageId;
            if ($pageId === $root) {
                break;
            }
            $pageId = (int)$rootline[$pageId]['pid'];
        }
        if ($parents === [] || end($parents) !== $root) {
            return [];
        }

        $references = $this->repository->references($parents);
        $globalIds = TerminologyRepository::glossaryIds($site->getConfiguration()['autotranslateGlobalGlossaries'] ?? null);
        $ids = $globalIds;
        foreach ($references as &$value) {
            $value = TerminologyRepository::glossaryIds($value);
            $ids = array_merge($ids, $value);
        }
        unset($value);

        $glossaries = $this->repository->glossaries($parents, array_values(array_unique($ids)));
        if ($placement !== []) {
            $uid = (int)$placement['uid'];
            unset($glossaries[$uid]);
            if (empty($placement['hidden']) && empty($placement['deleted'])
                && (in_array((int)$placement['pid'], $parents, true) || in_array($uid, $ids, true))) {
                $glossaries[$uid] = $placement;
                ksort($glossaries, SORT_NUMERIC);
            }
        }
        $layers = [];
        $base = [];
        foreach ($globalIds as $uid) {
            if (!empty($glossaries[$uid]['is_global'])) {
                $this->addTerms($base, $glossaries[$uid], $pending);
            }
        }
        $layers[] = $base;
        $local = [];
        foreach ($glossaries as $glossary) {
            if (empty($glossary['is_global'])) {
                $local[(int)$glossary['pid']][] = $glossary;
            }
        }
        foreach (array_reverse($parents) as $ancestor) {
            $layer = [];
            foreach ($local[$ancestor] ?? [] as $glossary) {
                $this->addTerms($layer, $glossary, $pending);
            }
            foreach ($references[$ancestor] ?? [] as $uid) {
                $glossary = $glossaries[$uid] ?? null;
                if ($glossary !== null && (!empty($glossary['is_global']) || $this->belongsToSite((int)$glossary['pid'], $site))) {
                    $this->addTerms($layer, $glossary, $pending);
                }
            }
            $layers[] = $layer;
        }
        return $layers;
    }

    private function addTerms(array &$layer, array $glossary, array $pending): void
    {
        $uid = (int)$glossary['uid'];
        if (array_key_exists($uid, $pending)) {
            $layer[$uid] = $pending[$uid];
        } elseif (!empty($glossary['published_terms'])) {
            $layer[$uid] = json_decode($glossary['published_terms'], true, 512, JSON_THROW_ON_ERROR);
        }
    }

    private function belongsToSite(int $pageId, Site $site): bool
    {
        try {
            return $this->siteFinder->getSiteByPageId($pageId)->getRootPageId() === $site->getRootPageId();
        } catch (SiteNotFoundException $error) {
            return false;
        }
    }

    private function merge(Site $site, array $layers, int $targetId, ?string $source, string $target): array
    {
        [$sourceLocale, $targetLocale] = $this->sitePair($site, $targetId, $source, $target);
        return TerminologyResolver::merge($layers, $sourceLocale, $targetLocale);
    }

    private function sitePair(Site $site, int $targetId, ?string $source, string $target): array
    {
        $sourceLocale = TerminologyResolver::siteLocale($site->getDefaultLanguage()) ?: TerminologyResolver::language($source ?? '');
        $targetLocale = TerminologyResolver::siteLocale($site->getLanguageById($targetId)) ?: TerminologyResolver::language($target);
        return [$sourceLocale, $targetLocale];
    }

    private function terminology(?string $source, string $target, array $entries): Terminology
    {
        if ($source === null || $source === '') {
            throw new \RuntimeException('Configure an explicit source language to use the published AutoTranslate glossary.');
        }
        return new Terminology($source, $target, array_map(static fn (array $term): array => [
            'source' => $term['source'],
            'target' => $term['target'],
        ], $entries));
    }

    private function requireAdapter(TranslationProviderInterface $provider): TerminologyTranslationProviderInterface
    {
        if (!$provider instanceof TerminologyTranslationProviderInterface) {
            throw new \RuntimeException('The configured translation provider does not support AutoTranslate terminology.');
        }
        return $provider;
    }

    private function validateEntries(array $terms): void
    {
        $pairs = [];
        foreach ($terms as $term) {
            $key = serialize([$term['source_language'], $term['target_language'], $term['source_term']]);
            if (isset($pairs[$key]) && $pairs[$key] !== $term['target_term']) {
                throw new \RuntimeException(sprintf('Conflicting glossary entries for "%s".', $term['source_term']));
            }
            $pairs[$key] = $term['target_term'];
        }
    }
}
