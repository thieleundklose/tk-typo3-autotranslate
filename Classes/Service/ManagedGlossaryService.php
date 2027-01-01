<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Service;

use Psr\Http\Message\ResponseInterface;
use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use ThieleUndKlose\Autotranslate\Translation\ConflictingGlossaryEntries;
use ThieleUndKlose\Autotranslate\Translation\DeepLTranslationProvider;
use ThieleUndKlose\Autotranslate\Translation\GlossaryMode;
use ThieleUndKlose\Autotranslate\Translation\Terminology;
use ThieleUndKlose\Autotranslate\Translation\TerminologyResolver;
use ThieleUndKlose\Autotranslate\Translation\TerminologyScopedProvider;
use ThieleUndKlose\Autotranslate\Translation\TerminologyTranslationProviderInterface;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderFactory;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;
use ThieleUndKlose\Autotranslate\Utility\TranslationHelper;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Exception\Page\PageNotFoundException;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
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

    /** @return array{scopes: int, combinations: int, entries: int, restored?: bool} */
    public function publish(
        int $glossaryId,
        bool $dryRun = false,
        array $synchronization = [],
        ?BackendUserAuthentication $editor = null
    ): array {
        $lock = $this->acquirePublicationLock();
        try {
            // Replacing a WebVision glossary already has its own recovery workflow.
            if (!$dryRun && empty($synchronization['replaceWebVision']) && empty($synchronization['resumeReplacement'])
                && !TranslationProviderFactory::usesCustomProvider()) {
                return $this->deepL->withPublicationPreparation(
                    fn (): array => $this->publishWithLock($glossaryId, false, $synchronization, $editor),
                    $synchronization['remoteId'] ?? null
                );
            }
            return $this->publishWithLock($glossaryId, $dryRun, $synchronization, $editor);
        } finally {
            $lock->release();
        }
    }

    private function publishWithLock(
        int $glossaryId, bool $dryRun, array $synchronization, ?BackendUserAuthentication $editor
    ): array {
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
        $plan = $this->publicationPlan($glossaryId, $terms, $published, !$dryRun && !TranslationProviderFactory::usesCustomProvider());
        $result = [
            'scopes' => $plan['scopes'],
            'combinations' => count($plan['combinations']),
            'entries' => count($terms),
        ];
        if ($editor !== null) {
            $this->assertPlanPermission($editor, $plan);
        }
        if ($resumeReplacement) {
            $apiKey = $synchronization['apiKey'];
            $replacement = $this->deepL->pendingReplacement($apiKey, $glossaryId);
            if ($replacement !== null) {
                $this->rememberPublishedBindings($glossaryId, $published, $replacement['previousId']);
            }
            $synchronization['combination'] = $this->deepL->resumeReplacement(
                $apiKey, $glossaryId, $plan['combinations'],
                function (Terminology $dictionary, array $pair, ?string $id) use ($plan, $apiKey): void {
                    $this->assertBindingGlossaryLimits($plan, $apiKey, $dictionary, $pair, $id);
                }
            );
        }
        if (!$dryRun) {
            $publishTerms = $publishedOnly ? null : fn () => $this->repository->publish($glossaryId, $terms, $inferredLanguagePair);
            if ($resumeReplacement && !isset($plan['combinations'][$synchronization['combination']])) {
                $this->deepL->forgetReplacement($synchronization['apiKey'], $glossaryId);
                throw new \RuntimeException('DeepL replacement completed. The draft has changed. Compare the current entries before publishing.');
            }
            if ($synchronization !== [] && !$resumeReplacement) {
                if ($this->deepL->pendingReplacement($synchronization['apiKey'], $glossaryId) !== null) {
                    throw new \RuntimeException('Finish the pending DeepL replacement first.');
                }
                [$glossary, $comparison] = $this->reviewSynchronization($glossaryId, $published, $plan, $synchronization, $editor);
                if ($comparison['restorationPending']
                    && $this->deepL->resumeSynchronizationRestoration($synchronization['apiKey'], $glossary, $comparison)) {
                    return $result + ['restored' => true];
                }
            }
            foreach (($publishedOnly ? [] : $plan['combinations']) as $key => [$provider, $terminology, $profileKey]) {
                if ($key !== ($synchronization['combination'] ?? '')) {
                    if ($provider instanceof DeepLTranslationProvider
                        && !($resumeReplacement && $profileKey === $synchronization['apiKey'])
                        && $this->deepL->pendingReplacement($profileKey, $glossaryId) !== null
                    ) {
                        throw new \RuntimeException('Finish the pending DeepL replacement first.');
                    }
                    if ($provider instanceof DeepLTranslationProvider) {
                        $this->deepL->prepare($profileKey, $terminology, function (?string $id, array $pair) use ($plan, $profileKey, $terminology): void {
                            $this->assertBindingGlossaryLimits($plan, $profileKey, $terminology, $pair, $id);
                        });
                    } else {
                        $provider->prepareTerminology($terminology);
                    }
                }
            }
            if ($synchronization !== [] && !$resumeReplacement) {
                [$glossary, $comparison] = $this->reviewSynchronization($glossaryId, $published, $plan, $synchronization, $editor);
                $apiKey = $synchronization['apiKey'];
                $dictionary = $plan['combinations'][$synchronization['combination']][1];
                $this->rememberPublishedBindings($glossaryId, $published, $glossary['glossary_id']);
                if ($comparison['replaceWebVision']) {
                    $this->deepL->replaceWebVisionGlossary($apiKey, $glossaryId, $glossary, $dictionary, $comparison);
                } else {
                    $this->deepL->synchronize($apiKey, $glossary, $dictionary, $comparison, $publishTerms);
                    $publishTerms = null;
                }
            }
            if ($publishTerms !== null) {
                $publishTerms();
            }
            if ($resumeReplacement || !empty($comparison['replaceWebVision'])) {
                $this->deepL->forgetReplacement($synchronization['apiKey'], $glossaryId);
            }
        }
        return $result;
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

    private function rememberPublishedBindings(int $glossaryId, array $published, string $remoteId): void
    {
        $plan = $this->publicationPlan($glossaryId, $published, $published, true);
        $this->deepL->rememberLegacyBindings($remoteId, $plan['active']);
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
        $comparison['restorationPending'] = $this->deepL->hasPendingSynchronizationRestoration($glossary['glossary_id'], $comparison['pair']);
        if ($comparison['restorationPending'] && !$comparison['replaceWebVision']) {
            // Recover the previously authorized change before evaluating a new publication.
            $comparison['blocked'] = '';
            return $comparison;
        }
        if ($comparison['blocked'] === '') {
            $comparison['blocked'] = $this->deepL->synchronizationBlock($glossary['glossary_id'], $terms, $plan['active'], $comparison);
        }
        if ($comparison['replaceWebVision'] && $comparison['blocked'] === '') {
            $comparison['blocked'] = $canReplaceWebVision
                ? $this->deepL->replacementBlock($glossary['glossary_id'])
                : 'Only administrators can replace a WebVision glossary.';
        }
        if ($comparison['blocked'] === '') {
            try {
                $this->assertBindingGlossaryLimits(
                    $plan, $apiKey, $terms, $comparison['pair'],
                    $comparison['replaceWebVision'] ? null : $glossary['glossary_id']
                );
            } catch (\RuntimeException $error) {
                $comparison['blocked'] = $error->getMessage();
            }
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
    public function assertPublishedGlossaryChange(
        BackendUserAuthentication $user, array $current, array $proposed, ?callable $projectedSite = null
    ): void {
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
        $before = $this->publishedGlossaryScope($user, $current, $pairs, $references);
        $after = $this->publishedGlossaryScope($user, $proposed, $pairs, $references, $projectedSite);
        if ($projectedSite !== null) {
            // A moved page can be an anchor in both its former site and its new site.
            $this->assertPageScope($user, $before);
        } else {
            $after += $before;
        }
        $this->assertPageScope($user, $after);
    }

    private function publishedGlossaryScope(
        BackendUserAuthentication $user, array $glossary, array $pairs, array $anchors, ?callable $projectedSite = null
    ): array {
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

        $storageSite = !$isGlobal && $projectedSite !== null ? $projectedSite($storagePageId) : null;
        $affected = [];
        foreach (array_unique($anchors) as $pageId) {
            $site = $projectedSite !== null ? $projectedSite($pageId) : $this->findSite($pageId);
            if ($site === null) {
                continue;
            }
            if (!$isGlobal && !($projectedSite !== null
                ? ($storageSite !== null && $storageSite->getRootPageId() === $site->getRootPageId())
                : $this->belongsToSite($storagePageId, $site))) {
                continue;
            }
            $source = $site->getDefaultLanguage()->toArray()['deeplSourceLang'] ?? null;
            foreach ($site->getConfiguration()['languages'] ?? [] as $language) {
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
        return $affected;
    }

    private function findSite(int $pageId, ?array $rootline = null): ?Site
    {
        try {
            return $this->siteFinder->getSiteByPageId($pageId, $rootline);
        } catch (PageNotFoundException | SiteNotFoundException $error) {
            return null;
        }
    }

    /** Read the site and rootline state after acquiring the lock shared by publication and record changes. */
    public function acquirePublicationLock(): LockingStrategyInterface
    {
        $lock = $this->lockFactory->createLocker(self::PUBLICATION_LOCK);
        if (!$lock->acquire()) {
            throw new \RuntimeException('Another glossary publication is running.');
        }
        try {
            $this->refreshPublicationContext();
            return $lock;
        } catch (\Throwable $error) {
            $lock->release();
            throw $error;
        }
    }

    /** The caller holds the publication lock until the record change has been written. */
    public function preparePublishedGlossaryChange(array $current, array $proposed): void
    {
        if (empty($current['published_terms']) || $current['published_terms'] === '[]') {
            return;
        }
        $this->prepareGlossaryPlacements([(int)$current['uid'] => $proposed], [(int)$current['pid'], (int)$proposed['pid']]);
    }

    /** The caller holds the publication lock through the entire TYPO3 page deletion. */
    public function preparePageDeletion(BackendUserAuthentication $user, int $pageId): void
    {
        $deletedPages = $this->pageBranch($pageId);
        $placements = [];
        foreach (array_chunk(array_keys($deletedPages), 500) as $pageIds) {
            foreach ($this->repository->glossaries($pageIds, [], true) as $uid => $glossary) {
                if (empty($glossary['published_terms']) || $glossary['published_terms'] === '[]') {
                    continue;
                }
                $proposed = ['deleted' => 1] + $glossary;
                $this->assertPublishedGlossaryChange($user, $glossary, $proposed);
                $placements[$uid] = $proposed;
            }
        }
        $this->prepareGlossaryPlacements($placements, [], $deletedPages);
    }

    /** The caller holds the publication lock through the TYPO3 page restoration. */
    public function preparePageRestoration(array $page): void
    {
        $pageId = (int)$page['uid'];
        $parentId = (int)$page['pid'];
        try {
            $parentLine = $parentId === 0 ? [] : array_values(GeneralUtility::makeInstance(RootlineUtility::class, $parentId)->get());
        } catch (PageNotFoundException $error) {
            return;
        }
        $parentSite = $this->findSite($parentId, $parentLine);
        $inherited = null;
        $branch = $this->pageBranch($pageId, $parentId);
        $contexts = [$pageId];
        if (count($branch) > 1) {
            $siteRoots = array_map(static fn (Site $site): int => $site->getRootPageId(), $this->siteFinder->getAllSites());
            $contexts = array_keys(array_intersect_key($branch, array_fill_keys(array_merge(
                $contexts, $siteRoots, $this->repository->scopePages()
            ), true)));
        }
        $references = [$pageId => TerminologyRepository::glossaryIds($page[TerminologyRepository::PAGE_RELATION] ?? null)];
        $projectedRootline = static function (int $contextId) use ($pageId, $branch, $parentLine): array {
            $line = [];
            for ($ancestor = $contextId; $ancestor !== $pageId; $ancestor = $branch[$ancestor]) {
                $line[] = ['uid' => $ancestor, 'pid' => $branch[$ancestor]];
            }
            $line[] = ['uid' => $pageId, 'pid' => $branch[$pageId]];
            return array_merge($line, $parentLine);
        };
        $ownsGlossary = function (int $pid, Site $site) use ($branch, $projectedRootline): bool {
            if (!isset($branch[$pid])) {
                return $this->belongsToSite($pid, $site);
            }
            $owner = $this->findSite($pid, $projectedRootline($pid));
            return $owner !== null && $owner->getRootPageId() === $site->getRootPageId();
        };
        $prepared = [];
        foreach ($contexts as $contextId) {
            $line = $projectedRootline($contextId);
            $site = $this->findSite($contextId, $line);
            if ($site === null || self::mode($site->getConfiguration()) !== GlossaryMode::NATIVE) {
                continue;
            }
            $before = $parentSite !== null && $parentSite->getRootPageId() === $site->getRootPageId()
                ? ($inherited ??= $this->layers($parentSite, $parentId, [], [], [], $parentLine))
                : [];
            $after = $this->layers($site, $contextId, [], [], $references, $line, $ownsGlossary);
            $this->prepareChangedLayers($site, $contextId, $before, $after, $prepared);
        }
    }

    /** @return array<int, int> Parent IDs of the page and its live default-language descendants, keyed by page ID. */
    private function pageBranch(int $pageId, int $parentId = 0): array
    {
        $branch = [$pageId => $parentId];
        $frontier = [$pageId];
        while ($frontier !== []) {
            $children = [];
            foreach ($this->repository->childPages($frontier) as $page) {
                $uid = (int)$page['uid'];
                if (!isset($branch[$uid])) {
                    $branch[$uid] = (int)$page['pid'];
                    $children[] = $uid;
                }
            }
            $frontier = $children;
        }

        return $branch;
    }

    private function prepareGlossaryPlacements(array $placements, array $pageIds, array $deletedPages = []): void
    {
        if ($placements === []) {
            return;
        }
        $pageIds = array_merge($this->repository->scopePages(), $pageIds);
        foreach ($this->siteFinder->getAllSites() as $site) {
            $pageIds[] = $site->getRootPageId();
        }
        $prepared = [];
        foreach (array_unique(array_filter($pageIds)) as $pageId) {
            if (isset($deletedPages[$pageId])) {
                continue;
            }
            try {
                $site = $this->siteFinder->getSiteByPageId($pageId);
            } catch (SiteNotFoundException $error) {
                continue;
            }
            if (self::mode($site->getConfiguration()) !== GlossaryMode::NATIVE) {
                continue;
            }
            $before = $this->layers($site, $pageId);
            $after = $this->layers($site, $pageId, [], $placements);
            $this->prepareChangedLayers($site, $pageId, $before, $after, $prepared);
        }
    }

    /** The caller holds the publication lock until the page assignment has been written. */
    public function preparePageGlossaryChange(int $pageId, array $glossaryIds, bool $newPage): void
    {
        if ($pageId <= 0) {
            return;
        }
        try {
            $site = $this->siteFinder->getSiteByPageId($pageId);
        } catch (SiteNotFoundException $error) {
            return;
        }
        if (self::mode($site->getConfiguration()) !== GlossaryMode::NATIVE) {
            return;
        }
        $prepared = [];
        if ($newPage) {
            $before = $this->layers($site, $pageId);
            $after = $before;
            $after[] = $this->referencedLayer($site, $glossaryIds, $this->repository->glossaries([], $glossaryIds));
            $this->prepareChangedLayers($site, $pageId, $before, $after, $prepared);
            return;
        }
        // An assignment changes the page itself and each descendant where the inherited layers change again.
        foreach (array_unique(array_merge([$pageId], $this->repository->scopePages())) as $contextPageId) {
            if (!$this->belongsToSite($contextPageId, $site)) {
                continue;
            }
            $before = $this->layers($site, $contextPageId);
            $after = $this->layers($site, $contextPageId, [], [], [$pageId => $glossaryIds]);
            $this->prepareChangedLayers($site, $contextPageId, $before, $after, $prepared);
        }
    }

    /** The caller releases this lock after TYPO3 writes the move and invalidates the rootlines. */
    public function beginPageMove(
        BackendUserAuthentication $user, int $pageId, int $originalPid, int $destination, int $target
    ): LockingStrategyInterface {
        $lock = $this->acquirePublicationLock();
        try {
            $page = BackendUtility::getRecord('pages', $pageId, 'pid');
            if ($page === null || (int)$page['pid'] !== $originalPid) {
                throw new \RuntimeException('The page changed while it was being moved. Refresh the page tree and try again.');
            }
            if ($target < 0) {
                $anchor = BackendUtility::getRecord('pages', -$target, 'pid');
                if ($anchor === null || (int)$anchor['pid'] !== $destination) {
                    throw new \RuntimeException('The destination page changed while the page was being moved. Refresh the page tree and try again.');
                }
            }
            if ($originalPid === $destination) {
                return $lock;
            }
            $this->preparePageMove($user, $pageId, $destination);
            return $lock;
        } catch (\Throwable $error) {
            $lock->release();
            throw $error;
        }
    }

    private function preparePageMove(BackendUserAuthentication $user, int $pageId, int $destination): void
    {
        try {
            $destinationLine = $destination === 0 ? [] : array_values(GeneralUtility::makeInstance(RootlineUtility::class, $destination)->get());
        } catch (PageNotFoundException $error) {
            throw new \RuntimeException('The destination page no longer exists.', 0, $error);
        }
        if (in_array($pageId, array_map('intval', array_column($destinationLine, 'uid')), true)) {
            throw new \RuntimeException('A page cannot be moved into its own branch.');
        }
        $projectedRootline = static function (array $line) use ($pageId, $destination, $destinationLine): array {
            $line = array_values($line);
            foreach ($line as $index => $page) {
                if ((int)$page['uid'] === $pageId) {
                    $line[$index]['pid'] = $destination;
                    return array_merge(array_slice($line, 0, $index + 1), $destinationLine);
                }
            }
            return $line;
        };
        $projectedSite = function (int $pid) use ($projectedRootline): ?Site {
            try {
                $line = $projectedRootline(GeneralUtility::makeInstance(RootlineUtility::class, $pid)->get());
                return $this->findSite($pid, $line);
            } catch (PageNotFoundException $error) {
                return null;
            }
        };
        $this->assertPageMovePublicationScope($user, $pageId, $projectedSite);

        $prepared = [];
        $contexts = array_merge([$pageId], $this->repository->scopePages());
        foreach ($this->siteFinder->getAllSites() as $site) {
            $contexts[] = $site->getRootPageId();
        }
        $ownsGlossary = static function (int $pid, Site $site) use ($projectedSite): bool {
            $owner = $projectedSite($pid);
            return $owner !== null && $owner->getRootPageId() === $site->getRootPageId();
        };
        foreach (array_unique($contexts) as $context) {
            try {
                $line = GeneralUtility::makeInstance(RootlineUtility::class, $context)->get();
                $projected = $projectedRootline($line);
                $site = $this->siteFinder->getSiteByPageId($context, $projected);
            } catch (PageNotFoundException | SiteNotFoundException $error) {
                continue;
            }
            if (self::mode($site->getConfiguration()) !== GlossaryMode::NATIVE) {
                continue;
            }
            try {
                $original = $this->siteFinder->getSiteByPageId($context, $line);
                $before = $original->getRootPageId() === $site->getRootPageId() ? $this->layers($site, $context, [], [], [], $line) : [];
            } catch (SiteNotFoundException $error) {
                $before = [];
            }
            $after = $this->layers($site, $context, [], [], [], $projected, $ownsGlossary);
            $this->prepareChangedLayers($site, $context, $before, $after, $prepared);
        }
    }

    private function assertPageMovePublicationScope(BackendUserAuthentication $user, int $pageId, callable $projectedSite): void
    {
        if ($user->isAdmin()) {
            return;
        }

        $changesSite = function (int $pid) use ($projectedSite): bool {
            $current = $this->findSite($pid);
            $projected = $projectedSite($pid);
            return ($current !== null ? $current->getRootPageId() : null)
                !== ($projected !== null ? $projected->getRootPageId() : null);
        };
        // A nested site keeps its own root when an ancestor is moved.
        if (!$changesSite($pageId)) {
            return;
        }
        $changedStoragePages = array_filter(array_keys($this->pageBranch($pageId)), $changesSite);
        foreach (array_chunk($changedStoragePages, 500) as $pageIds) {
            foreach ($this->repository->glossaries($pageIds, [], true) as $glossary) {
                if (empty($glossary['is_global'])) {
                    $this->assertPublishedGlossaryChange($user, $glossary, $glossary, $projectedSite);
                }
            }
        }
    }

    private function prepareChangedLayers(Site $site, int $pageId, array $before, array $after, array &$prepared, ?string $apiKey = null): void
    {
        if ($before === $after || !array_filter($after)) {
            return;
        }
        $source = $site->getDefaultLanguage()->toArray()['deeplSourceLang'] ?? '';
        if ($source === '') {
            return;
        }
        $custom = TranslationProviderFactory::usesCustomProvider();
        if (!$custom) {
            $apiKey ??= $this->siteApiKey($site, $this->siteFinder->getAllSites());
            if ($apiKey === '') {
                return;
            }
        }
        foreach ($site->getConfiguration()['languages'] ?? [] as $language) {
            $languageId = (int)$language['languageId'];
            $target = $language['deeplTargetLang'] ?? '';
            if ($languageId === 0 || empty($language['enabled']) || $target === '') {
                continue;
            }
            $entries = $this->merge($site, $after, $languageId, $source, $target);
            if ($entries === []) {
                continue;
            }
            $terminology = $this->terminology($source, $target, $entries);
            if (!$this->terminologyChanged($terminology, $site, $before, $languageId)) {
                continue;
            }
            if ($custom) {
                $this->prepareCustomTerminology($terminology, $pageId, $prepared);
                continue;
            }
            $key = $this->deepL->contextFingerprint($apiKey, $terminology);
            try {
                if (!isset($prepared[$key])) {
                    $prepared[$key] = $this->deepL->prepare($apiKey, $terminology, function (?string $id) use ($language, $pageId): void {
                        $this->assertGlossaryLimit($language, $id, $pageId);
                    });
                } else {
                    $this->assertGlossaryLimit($language, $prepared[$key], $pageId);
                }
            } catch (\RuntimeException | \JsonException $error) {
                throw new \RuntimeException(sprintf(
                    'DeepL could not prepare the terminology for %s → %s on page %d. %s',
                    $source, $target, $pageId, $error->getMessage()
                ), 0, $error);
            }
        }
    }

    /** @param callable(SiteFinder): ResponseInterface $change */
    public function withSiteGlossaryLock(callable $change, ?callable $persisted = null): ResponseInterface
    {
        $lock = $this->acquirePublicationLock();
        try {
            $response = $persisted === null
                ? $change($this->siteFinder)
                : $this->deepL->withSitePreparation(fn (): ResponseInterface => $change($this->siteFinder), $persisted);
            if (!method_exists($this->siteFinder, 'siteConfigurationChanged')) {
                // The core writer refreshes the shared finder. Reload the separate legacy finder too.
                $this->refreshPublicationContext();
            }
            return $response;
        } finally {
            $lock->release();
        }
    }

    private function refreshPublicationContext(): void
    {
        TranslationHelper::clearRuntimeRootlines();
        if (method_exists($this->siteFinder, 'siteConfigurationChanged')) {
            $this->siteFinder->siteConfigurationChanged();
        } else {
            // TYPO3 v11 and v12 retain mappings for sites removed since the finder was initialized.
            $this->siteFinder = new SiteFinder(GeneralUtility::makeInstance(SiteConfiguration::class));
        }
        $this->siteFinder->getAllSites(false);
    }

    /** The caller holds the publication lock through loading, preparing and saving the configuration. */
    public function prepareSiteGlossarySave(Site $site, ?Site $previous): void
    {
        $before = $this->siteFinder->getAllSites();
        $after = $before;
        if ($previous !== null) {
            unset($after[$previous->getIdentifier()]);
        }
        $after[$site->getIdentifier()] = $site;
        // TYPO3 discovers site directories in name order.
        ksort($after, SORT_STRING);
        $custom = TranslationProviderFactory::usesCustomProvider();
        $apiKey = $custom ? '' : $this->siteApiKey($site, $after);
        $previousKey = $custom || $previous === null ? '' : $this->siteApiKey($previous, $before);
        $this->prepareSiteGlossaryChange($site, $previous, $apiKey, $previousKey);
        $parent = $previous === null ? $this->findSite($site->getRootPageId()) : null;
        $this->prepareAffectedSites($before, $after, $site, $parent, false);
    }

    /** The caller holds the publication lock until the site configuration has been removed. */
    public function prepareSiteGlossaryRemoval(Site $site): void
    {
        $root = $site->getRootPageId();
        try {
            $rootline = GeneralUtility::makeInstance(RootlineUtility::class, $root)->get();
        } catch (PageNotFoundException $error) {
            $rootline = [];
        }
        $parentLine = array_filter($rootline, static fn (array $page): bool => (int)$page['uid'] !== $root);
        $parent = $this->findSite($root, $parentLine);
        $before = $this->siteFinder->getAllSites();
        $after = $before;
        unset($after[$site->getIdentifier()]);
        $this->prepareAffectedSites($before, $after, $site, $parent, true);
    }

    /** Bindings needed when a site rename changes the fallback API key before its form fields are written. */
    public function preparationForRenamedSite(array $before, array $after): array
    {
        $previousByRoot = [];
        foreach ($before as $site) {
            $previousByRoot[$site->getRootPageId()] = $this->siteApiKey($site, $before);
        }
        $changed = [];
        foreach ($after as $site) {
            $root = $site->getRootPageId();
            if ($this->siteApiKey($site, $after) !== ($previousByRoot[$root] ?? '')) {
                $changed[$root] = $site;
            }
        }
        $bindings = [];
        if ($changed !== []) {
            $this->refreshPublicationContext();
            foreach ($this->publicationPlan(0, [], [], true, $changed)['activeContexts'] as $context) {
                $bindings[] = $this->deepL->contextFingerprint($context['apiKey'], $context['terms']);
                $bindings[] = $this->deepL->fingerprint($context['apiKey'], $context['terms']);
            }
        }

        return [
            'retainedBindings' => $bindings,
            'prepare' => function (array $verifiedBindings) use ($changed, $after, $previousByRoot): void {
                foreach ($changed as $root => $site) {
                    $this->prepareSiteGlossaryChange(
                        $site, $site, $this->siteApiKey($site, $after), $previousByRoot[$root], null, [], $verifiedBindings
                    );
                }
            },
        ];
    }

    private function siteApiKey(Site $site, array $sites): string
    {
        return (string)TranslationHelper::apiKey($site->getRootPageId(), $site, $sites)['key'];
    }

    private function prepareAffectedSites(array $before, array $after, Site $changed, ?Site $parent, bool $removing): void
    {
        $custom = TranslationProviderFactory::usesCustomProvider();
        if ($custom && $parent === null) {
            return;
        }
        foreach (array_intersect_key($after, $before) as $site) {
            if ($site->getRootPageId() === $changed->getRootPageId()) {
                continue;
            }
            $apiKey = $custom ? '' : $this->siteApiKey($site, $after);
            $previousKey = $custom ? '' : $this->siteApiKey($site, $before);
            if ($parent === null || $site->getRootPageId() !== $parent->getRootPageId()) {
                if ($apiKey !== $previousKey) {
                    $this->prepareSiteGlossaryChange($site, $site, $apiKey, $previousKey);
                }
                continue;
            }
            $ownsGlossary = function (int $pid, Site $site) use ($changed, $removing): bool {
                $parentOwnsPage = $this->belongsToSite($pid, $site);
                $nestedOwnsPage = $this->belongsToSite($pid, $changed);
                return $removing ? ($parentOwnsPage || $nestedOwnsPage) : ($parentOwnsPage && !$nestedOwnsPage);
            };
            if ($apiKey !== $previousKey) {
                $this->prepareSiteGlossaryChange($site, $site, $apiKey, $previousKey, $ownsGlossary, [$changed->getRootPageId()]);
            } elseif (self::mode($site->getConfiguration()) === GlossaryMode::NATIVE) {
                $this->prepareParentSiteGlossaries($site, $changed->getRootPageId(), $ownsGlossary, $apiKey);
            }
        }
    }

    private function prepareParentSiteGlossaries(Site $parent, int $nestedRoot, callable $ownsGlossary, string $apiKey): void
    {
        $prepared = [];
        $contexts = array_merge([$parent->getRootPageId(), $nestedRoot], $this->repository->scopePages());
        foreach (array_unique($contexts) as $pageId) {
            if (!$ownsGlossary($pageId, $parent)) {
                continue;
            }
            $before = $this->belongsToSite($pageId, $parent) ? $this->layers($parent, $pageId) : [];
            $after = $this->layers($parent, $pageId, [], [], [], null, $ownsGlossary);
            $this->prepareChangedLayers($parent, $pageId, $before, $after, $prepared, $apiKey);
        }
    }

    private function prepareSiteGlossaryChange(
        Site $site, ?Site $previous, string $apiKey, string $previousKey, ?callable $ownsGlossary = null, array $additionalPages = [], array $verifiedBindings = []
    ): void {
        $configuration = $site->getConfiguration();
        if (!GlossaryMode::allowsSiteGlossaries($configuration)) {
            return;
        }
        $mode = self::mode($configuration);
        $custom = TranslationProviderFactory::usesCustomProvider();
        $root = $site->getRootPageId();
        $source = $site->getDefaultLanguage()->toArray()['deeplSourceLang'] ?? '';
        $previousConfiguration = $previous === null ? [] : $previous->getConfiguration();
        $previousSource = $previous === null ? '' : ($previous->getDefaultLanguage()->toArray()['deeplSourceLang'] ?? '');
        $verifyAll = $previous === null || !GlossaryMode::allowsSiteGlossaries($previousConfiguration)
            || $apiKey !== $previousKey || TerminologyResolver::baseLanguage($source) !== TerminologyResolver::baseLanguage($previousSource);
        $native = $mode === GlossaryMode::NATIVE;
        $prepareAll = $native && ($previous === null || self::mode($previousConfiguration) !== GlossaryMode::NATIVE
            || $apiKey !== $previousKey || $source !== $previousSource
            || TerminologyResolver::siteLocale($previous->getDefaultLanguage()) !== TerminologyResolver::siteLocale($site->getDefaultLanguage()));
        $globalsChanged = $native && !$prepareAll
            && TerminologyRepository::glossaryIds($previousConfiguration['autotranslateGlobalGlossaries'] ?? null)
                !== TerminologyRepository::glossaryIds($configuration['autotranslateGlobalGlossaries'] ?? null);
        $previousLanguages = array_column($previousConfiguration['languages'] ?? [], null, 'languageId');
        $nativeLanguages = [];
        $inventory = null;
        $field = DeepLTerminologyStore::SITE_LANGUAGE_FIELD;
        foreach ($configuration['languages'] ?? [] as $language) {
            $languageId = (int)$language['languageId'];
            if ($languageId === 0 || empty($language['enabled'])) {
                continue;
            }
            $full = !$custom && $this->hasFullGlossarySelection($language);
            if ($full) {
                $this->assertGlossaryLimit($language, '', $root);
            }
            $target = $language['deeplTargetLang'] ?? '';
            $oldLanguage = $previousLanguages[$languageId] ?? [];
            if (!$custom) {
                $selected = DeepLTerminologyStore::selectedIds($language[$field] ?? null);
                if (!$verifyAll && !empty($oldLanguage['enabled'])
                    && TerminologyResolver::language($target) === TerminologyResolver::language($oldLanguage['deeplTargetLang'] ?? '')) {
                    // Existing selections can be removed or reordered without contacting DeepL.
                    $selected = array_diff($selected, DeepLTerminologyStore::selectedIds($oldLanguage[$field] ?? null));
                }
                $this->assertSiteGlossarySelection($apiKey, $source, $target, $selected, $inventory);
            }
            if ($source === '' || $target === '') {
                continue;
            }
            if ($native) {
                $prepare = $prepareAll || empty($oldLanguage['enabled']) || ($oldLanguage['deeplTargetLang'] ?? '') !== $target
                    || TerminologyResolver::siteLocale($previous->getLanguageById($languageId)) !== TerminologyResolver::siteLocale($site->getLanguageById($languageId));
                if ($prepare || $full || $globalsChanged) {
                    $nativeLanguages[] = [$language, $prepare];
                }
            } elseif ($full && $mode === GlossaryMode::WEBVISION && $apiKey !== '') {
                $provider = TranslationProviderFactory::create($apiKey);
                try {
                    $glossary = GeneralUtility::makeInstance(GlossaryService::class)
                        ->getGlossaryForProvider($source, $target, $root, $provider);
                } catch (\DeepL\DeepLException $error) {
                    throw new \RuntimeException('DeepL could not verify the linked WebVision glossary. Check the connection and try again.', 0, $error);
                }
                $this->assertGlossaryLimit($language, $glossary->glossaryId ?? '', $root);
            }
        }
        if ($nativeLanguages === []) {
            return;
        }
        $prepared = [];
        foreach (array_unique(array_merge([$root], $additionalPages, $this->repository->scopePages())) as $pageId) {
            if ($pageId !== $root && !($ownsGlossary ?? [$this, 'belongsToSite'])($pageId, $site)) {
                continue;
            }
            $layers = $this->layers($site, $pageId, [], [], [], null, $ownsGlossary);
            $previousLayers = null;
            foreach ($nativeLanguages as [$language, $prepare]) {
                $languageId = (int)$language['languageId'];
                $target = $language['deeplTargetLang'];
                $entries = $this->merge($site, $layers, $languageId, $source, $target);
                if ($entries === []) {
                    continue;
                }
                $terms = $this->terminology($source, $target, $entries);
                if (!$prepare && $globalsChanged) {
                    $previousLayers ??= $this->layers($previous, $pageId);
                    $prepare = $this->terminologyChanged($terms, $previous, $previousLayers, $languageId);
                }
                if ($custom) {
                    if ($prepare) {
                        $this->prepareCustomTerminology($terms, $pageId, $prepared);
                    }
                    continue;
                }
                $key = $this->deepL->contextFingerprint($apiKey, $terms);
                if ($prepare && $apiKey !== '' && !isset($prepared[$key])) {
                    // Only bindings verified during this same locked operation can skip another DeepL check.
                    $verified = $verifiedBindings[$key] ?? null;
                    $prepared[$key] = $verified !== null && $verified === $this->deepL->boundId($apiKey, $terms)
                        ? $verified
                        : $this->deepL->prepare($apiKey, $terms, function (?string $id) use ($language, $pageId): void {
                            $this->assertGlossaryLimit($language, $id, $pageId);
                        });
                }
                $id = $prepared[$key] ?? $this->deepL->boundId($apiKey, $terms);
                $this->assertGlossaryLimit($language, $id !== '' ? $id : null, $pageId);
            }
        }
    }

    private function prepareCustomTerminology(Terminology $terms, int $pageId, array &$prepared): void
    {
        $key = $terms->fingerprint();
        if (isset($prepared[$key])) {
            return;
        }
        try {
            $this->requireAdapter(TranslationProviderFactory::create(null))->prepareTerminology($terms);
            $prepared[$key] = true;
        } catch (\Exception $error) {
            throw new \RuntimeException(sprintf(
                'The translation provider could not prepare the terminology for %s → %s on page %d. %s',
                $terms->sourceLanguage, $terms->targetLanguage, $pageId, $error->getMessage()
            ), 0, $error);
        }
    }

    private function assertSiteGlossarySelection(
        string $apiKey, string $source, string $target, array $selected, ?array &$inventory
    ): void {
        if ($selected === []) {
            return;
        }
        if ($apiKey === '' || $source === '' || $target === '') {
            throw new \RuntimeException('Configure a DeepL API key and a source and target language to use the selected DeepL glossaries.');
        }
        $inventory ??= $this->deepL->inventory($apiKey);
        $available = $this->deepL->glossariesForPair($apiKey, $source, $target, $inventory);
        $unavailable = array_diff($selected, array_keys($available));
        if ($unavailable !== []) {
            throw new \RuntimeException(sprintf(
                'The selected DeepL glossaries are unavailable for %s → %s: %s. Update the selection in Site Configuration.',
                $source, $target, implode(', ', $unavailable)
            ));
        }
    }

    private function hasFullGlossarySelection(array $language): bool
    {
        return count(DeepLTerminologyStore::selectedIds($language[DeepLTerminologyStore::SITE_LANGUAGE_FIELD] ?? null))
            >= DeepLTerminologyStore::MAX_TRANSLATION_GLOSSARIES;
    }

    private function assertBindingGlossaryLimits(array $plan, string $apiKey, Terminology $terms, array $pair, ?string $id): void
    {
        foreach ($plan['activeContexts'] as $context) {
            if ($context['apiKey'] === $apiKey && $this->hasFullGlossarySelection($context['language'])
                && $this->deepL->bindingWillApply($apiKey, $context['terms'], $terms, $pair)) {
                $this->assertGlossaryLimit($context['language'], $id, $context['pageId']);
            }
        }
    }

    private function assertGlossaryLimit(array $language, ?string $additionalId, int $pageId): void
    {
        $selected = DeepLTerminologyStore::selectedIds($language[DeepLTerminologyStore::SITE_LANGUAGE_FIELD] ?? null);
        try {
            if ($additionalId === null) {
                DeepLTerminologyStore::assertTranslationLimit(count($selected) + 1);
            } else {
                DeepLTerminologyStore::translationIds($selected, $additionalId);
            }
        } catch (\RuntimeException $error) {
            throw new \RuntimeException(sprintf('Page %d, language %d. %s', $pageId, $language['languageId'], $error->getMessage()), 0, $error);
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

    private function publicationPlan(
        int $glossaryId, array $terms, array $published, bool $trackActive = false, ?array $sitesByRoot = null
    ): array {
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
            if ($sitesByRoot !== null && !isset($sitesByRoot[$site->getRootPageId()])) {
                continue;
            }
            $configuration = $site->getConfiguration();
            if (self::mode($configuration) !== GlossaryMode::NATIVE) {
                continue;
            }
            $layers = $this->layers($site, $pageId, [$glossaryId => $terms]);
            $inScope = (bool)array_filter($layers, static fn (array $layer): bool => array_key_exists($glossaryId, $layer));
            if (!$inScope && !$trackActive) {
                continue;
            }
            $matchesPage = false;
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
                $apiKey = $apiKeys[$siteId] ??= $this->siteApiKey($site, $sites);
                $contextKey = $pageId . ':' . (int)$language['languageId'];
                if ($trackActive && $apiKey !== '') {
                    $activeContexts[$contextKey] = [
                        'apiKey' => $apiKey,
                        'terms' => $terminology,
                        'pageId' => $pageId,
                        'language' => $language,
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
    private function layers(Site $site, int $pageId, array $pending = [], array $placements = [], array $pageReferences = [], ?array $rootline = null, ?callable $ownsGlossary = null): array
    {
        $parents = [];
        $root = $site->getRootPageId();
        $rootline ??= GeneralUtility::makeInstance(RootlineUtility::class, $pageId)->get();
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
        foreach ($parents as $ancestor) {
            $references[$ancestor] = $pageReferences[$ancestor] ?? TerminologyRepository::glossaryIds($references[$ancestor] ?? null);
            $ids = array_merge($ids, $references[$ancestor]);
        }

        $glossaries = $this->repository->glossaries($parents, array_values(array_unique($ids)));
        foreach ($placements as $uid => $placement) {
            unset($glossaries[$uid]);
            if (empty($placement['hidden']) && empty($placement['deleted'])
                && (in_array((int)$placement['pid'], $parents, true) || in_array($uid, $ids, true))) {
                $glossaries[$uid] = $placement;
            }
        }
        if ($placements !== []) {
            ksort($glossaries, SORT_NUMERIC);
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
            $layers[] = array_replace($layer, $this->referencedLayer($site, $references[$ancestor], $glossaries, $pending, $ownsGlossary));
        }
        return $layers;
    }

    private function referencedLayer(Site $site, array $ids, array $glossaries, array $pending = [], ?callable $ownsGlossary = null): array
    {
        $layer = [];
        foreach ($ids as $uid) {
            $glossary = $glossaries[$uid] ?? null;
            if ($glossary !== null && (!empty($glossary['is_global'])
                || ($ownsGlossary ?? [$this, 'belongsToSite'])((int)$glossary['pid'], $site))) {
                $this->addTerms($layer, $glossary, $pending);
            }
        }
        return $layer;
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
        if ($pageId <= 0) {
            return false;
        }
        try {
            $currentRoot = $this->siteFinder->getSiteByPageId($pageId)->getRootPageId();
        } catch (SiteNotFoundException $error) {
            $currentRoot = 0;
        }
        $root = $site->getRootPageId();
        if ($currentRoot === $root) {
            return true;
        }
        try {
            $this->siteFinder->getSiteByRootPageId($root);
            return false;
        } catch (SiteNotFoundException $error) {
            // While configuring a new site, its root is not yet registered with SiteFinder.
            try {
                foreach (GeneralUtility::makeInstance(RootlineUtility::class, $pageId)->get() as $ancestor) {
                    if ((int)$ancestor['uid'] === $root) {
                        return true;
                    }
                    if ((int)$ancestor['uid'] === $currentRoot) {
                        break;
                    }
                }
            } catch (PageNotFoundException $error) {
                return false;
            }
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

    private function terminologyChanged(Terminology $terms, Site $previousSite, array $previousLayers, int $languageId): bool
    {
        try {
            $entries = $this->merge($previousSite, $previousLayers, $languageId, $terms->sourceLanguage, $terms->targetLanguage);
        } catch (ConflictingGlossaryEntries $error) {
            // A valid replacement still needs preparation when the old terms could not be used.
            return true;
        }
        return $terms->entries !== $this->terminology($terms->sourceLanguage, $terms->targetLanguage, $entries)->entries;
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
