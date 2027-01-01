<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Service;

use ThieleUndKlose\Autotranslate\Translation\DeepLTranslationProvider;
use ThieleUndKlose\Autotranslate\Translation\Terminology;
use ThieleUndKlose\Autotranslate\Translation\TerminologyResolver;
use ThieleUndKlose\Autotranslate\Utility\DeeplApiHelper;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class DeepLTerminologyStore
{
    public const SITE_LANGUAGE_FIELD = 'autotranslateDeepLGlossaryIds';
    public const MAX_TRANSLATION_GLOSSARIES = 5;

    private const TABLE = 'tx_autotranslate_glossary_resource';
    private const REPLACEMENTS = 'autotranslate.deeplGlossaryReplacement';
    private const SYNCHRONIZATION_RESTORATIONS = 'autotranslate.deeplSynchronizationRestorations';
    private const PENDING_CREATIONS = 'autotranslate.deeplSiteGlossaryCreations';

    private ConnectionPool $pool;
    private RequestFactory $requests;

    /** Original bindings and newly created resources for the current site change. */
    private ?array $preparation = null;

    public function __construct(ConnectionPool $pool, RequestFactory $requests)
    {
        $this->pool = $pool;
        $this->requests = $requests;
    }

    public function getId(string $apiKey, Terminology $terms): string
    {
        $id = $this->boundId($apiKey, $terms);
        if ($id === '') {
            throw new \RuntimeException('Publish the AutoTranslate glossary for this branch and DeepL profile before translating.');
        }
        return $id;
    }

    public function boundId(string $apiKey, Terminology $terms): string
    {
        return $this->boundDictionary($apiKey, $terms)['remote_id'] ?? '';
    }

    public function boundDictionary(string $apiKey, Terminology $terms): ?array
    {
        $connection = $this->pool->getConnectionForTable(self::TABLE);
        foreach ($this->translationPairs($terms->sourceLanguage, $terms->targetLanguage) as $pair) {
            $binding = $connection->select(
                ['remote_id', 'source_lang', 'target_lang'], self::TABLE,
                ['fingerprint' => $this->fingerprint($apiKey, $terms, $pair['target_lang'])]
            )->fetchAssociative();
            if ($binding !== false && $binding['remote_id'] !== '') {
                return [
                    'remote_id' => $binding['remote_id'],
                    'source_lang' => $binding['source_lang'] ?: $pair['source_lang'],
                    'target_lang' => $binding['target_lang'] ?: $pair['target_lang'],
                ];
            }
        }
        return null;
    }

    public function bindingWillApply(string $apiKey, Terminology $current, Terminology $incoming, array $newPair): bool
    {
        $fingerprint = $this->fingerprint($apiKey, $incoming, $newPair['target_lang']);
        $exact = $this->contextFingerprint($apiKey, $current);
        if ($exact === $fingerprint) {
            return true;
        }
        if ($this->fingerprint($apiKey, $current) !== $fingerprint) {
            return false;
        }
        // A base binding is used only if there is no regional binding left to override it.
        return $exact === $this->contextFingerprint($apiKey, $incoming)
            || $this->pool->getConnectionForTable(self::TABLE)->count('*', self::TABLE, ['fingerprint' => $exact]) === 0;
    }

    /** Backfill only bindings whose expected terms can be recovered from a published context. */
    public function rememberLegacyBindings(string $id, array $active): void
    {
        $connection = $this->pool->getConnectionForTable(self::TABLE);
        foreach ($active as [$apiKey, $terms]) {
            foreach ($this->translationPairs($terms->sourceLanguage, $terms->targetLanguage) as $pair) {
                $criteria = ['fingerprint' => $this->fingerprint($apiKey, $terms, $pair['target_lang'])];
                $binding = $connection->select(['remote_id', 'source_lang', 'target_lang', 'dictionary_checksum'], self::TABLE, $criteria)
                    ->fetchAssociative();
                if ($binding === false || $binding['remote_id'] !== $id || $binding['dictionary_checksum'] !== '') {
                    continue;
                }
                $connection->update(self::TABLE, [
                    'source_lang' => $binding['source_lang'] ?: $pair['source_lang'],
                    'target_lang' => $binding['target_lang'] ?: $pair['target_lang'],
                    'dictionary_checksum' => $this->dictionaryChecksum($terms),
                ], $criteria + ['remote_id' => $id, 'dictionary_checksum' => '']);
            }
        }
    }

    public function inventory(string $apiKey): array
    {
        return array_column($this->request($apiKey, 'GET')['glossaries'] ?? [], null, 'glossary_id');
    }

    /** @param string|array|null $value */
    public static function selectedIds($value): array
    {
        $values = is_array($value) ? $value : explode(',', (string)$value);
        $ids = [];
        foreach ($values as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $ids[] = trim($entry);
            }
        }
        return array_values(array_unique($ids));
    }

    public static function translationIds(array $selected, ?string $additional = null): array
    {
        if ($additional !== null && $additional !== '') {
            $selected[] = $additional;
        }
        $ids = self::selectedIds($selected);
        self::assertTranslationLimit(count($ids));
        return $ids;
    }

    public static function assertTranslationLimit(int $count): void
    {
        if ($count > self::MAX_TRANSLATION_GLOSSARIES) {
            throw new \RuntimeException(sprintf(
                'DeepL supports up to %d glossaries per translation. This translation would use %d. Reduce the selection in Site Configuration.',
                self::MAX_TRANSLATION_GLOSSARIES, $count
            ));
        }
    }

    public function glossariesForPair(string $apiKey, string $source, string $target, ?array $inventory = null): array
    {
        $pairs = $this->translationPairs($source, $target);
        return array_filter($inventory ?? $this->inventory($apiKey), fn (array $glossary): bool =>
            $this->matchingDictionary($glossary, $pairs) !== null
        );
    }

    public function dictionaryRevision(string $apiKey, string $id, string $source, string $target): string
    {
        $pairs = $this->translationPairs($source, $target);
        $pair = $pairs[0];
        if (count($pairs) > 1) {
            $glossary = $this->glossary($apiKey, $id);
            $match = $this->matchingDictionary($glossary ?? [], $pairs);
            $pair = $match === null ? null : [
                'source_lang' => $match['source_lang'],
                'target_lang' => $match['target_lang'],
            ];
        }
        $dictionary = null;
        if ($pair !== null) {
            $result = $this->request($apiKey, 'GET', '/' . rawurlencode($id) . '/entries?' . http_build_query($pair), null, true);
            $dictionary = $this->dictionary($result, $pair);
        }
        if (!is_string($dictionary['entries'] ?? null) || ($dictionary['entries_format'] ?? '') !== 'tsv') {
            throw new \RuntimeException(sprintf(
                'DeepL glossary %s is unavailable for %s → %s. Check the glossary selection in Site Configuration.',
                $id, $pairs[0]['source_lang'], $pairs[0]['target_lang']
            ));
        }
        return hash('sha256', $dictionary['entries']);
    }

    private function translationPairs(string $source, string $target): array
    {
        $source = TerminologyResolver::baseLanguage($source);
        $targets = array_unique([TerminologyResolver::language($target), TerminologyResolver::baseLanguage($target)]);
        return array_map(static fn (string $language): array => ['source_lang' => $source, 'target_lang' => $language], $targets);
    }

    private function matchingDictionary(array $glossary, array $pairs): ?array
    {
        foreach ($pairs as $pair) {
            $dictionary = $this->dictionary($glossary, $pair);
            if ($dictionary !== null) {
                return $dictionary;
            }
        }
        return null;
    }

    public function glossary(string $apiKey, string $id): ?array
    {
        $glossary = $this->request($apiKey, 'GET', '/' . rawurlencode($id), null, true);
        return ($glossary['glossary_id'] ?? '') === $id ? $glossary : null;
    }

    public function pendingReplacement(string $apiKey, int $glossaryId): ?array
    {
        return GeneralUtility::makeInstance(Registry::class)->get(self::REPLACEMENTS, $this->replacementKey($apiKey, $glossaryId));
    }

    /** Caller holds the publication lock. */
    public function replaceWebVisionGlossary(string $apiKey, int $glossaryId, array $glossary, Terminology $terms, array $comparison): void
    {
        if ($this->pendingReplacement($apiKey, $glossaryId) !== null) {
            throw new \RuntimeException('Finish the pending DeepL replacement first.');
        }
        if (empty($glossary['dictionaries']) || !is_array($glossary['dictionaries'])) {
            throw new \RuntimeException('DeepL did not return the language pairs of the glossary to replace.');
        }
        $id = $glossary['glossary_id'];
        $this->assertCompatibleComparison($comparison);
        $pair = $comparison['pair'];
        $payload = $this->payload($terms, $pair);
        $original = [];
        foreach ($glossary['dictionaries'] as $dictionary) {
            $originalPair = [
                'source_lang' => strtolower($dictionary['source_lang']),
                'target_lang' => strtolower($dictionary['target_lang']),
            ];
            $entries = $this->dictionaryEntries($apiKey, $id, $originalPair);
            $key = $this->pairKey($originalPair);
            if (!isset($dictionary['entry_count']) || isset($original[$key])
                || count($this->entryMap($entries)) !== (int)$dictionary['entry_count']
            ) {
                throw new \RuntimeException('DeepL did not return a complete backup of the glossary.');
            }
            $original[$key] = $originalPair + ['entries_format' => 'tsv', 'entries' => $entries];
        }

        $key = $this->pairKey($pair);
        $selected = $original[$key] ?? null;
        $remote = $selected === null ? [] : $this->entryMap($selected['entries']);
        if (!hash_equals($comparison['fingerprint'], $this->comparisonFingerprint($apiKey, $terms, $glossary, $pair, $selected !== null, $remote))) {
            throw new \RuntimeException('The DeepL dictionary changed while it was being backed up. Compare the entries again.');
        }

        $dictionaries = [$key => $payload] + $original;
        $replacement = [
            'previousId' => $id,
            'name' => 'AutoTranslate replacement ' . bin2hex(random_bytes(16)),
            'original' => array_values($original),
            'dictionaries' => array_values($dictionaries),
            'source' => $terms->sourceLanguage,
            'target' => $terms->targetLanguage,
            'pair' => $pair,
            'entries' => $terms->entries,
        ];
        $blocked = $this->replacementBlock($id);
        if ($blocked !== '') {
            throw new \RuntimeException($blocked);
        }
        $this->saveReplacement($apiKey, $glossaryId, $replacement);
        $this->request($apiKey, 'DELETE', '/' . rawurlencode($id), null, true);
        $this->completeReplacement($apiKey, $glossaryId, $replacement, $terms);
    }

    /** Caller holds the publication lock. A retry never deletes a remote glossary. */
    public function resumeReplacement(string $apiKey, int $glossaryId, array $combinations, ?callable $checkBinding = null): string
    {
        $replacement = $this->replacementAfterDeletion($apiKey, $glossaryId);
        if (!empty($replacement['restoring'])) {
            throw new \RuntimeException('Finish restoring the original DeepL glossary first.');
        }
        $terms = new Terminology($replacement['source'], $replacement['target'], $replacement['entries']);
        $pair = $replacement['pair'] ?? $this->pair($terms);
        if (!empty($replacement['creationRejected'])) {
            $candidates = [];
            foreach ($combinations as $key => [$provider, $candidate, $profileKey]) {
                if ($provider instanceof DeepLTranslationProvider
                    && $profileKey === $apiKey && in_array(array_map('strtolower', $pair), $this->translationPairs($candidate->sourceLanguage, $candidate->targetLanguage), true)
                ) {
                    $candidates[$key] = $candidate;
                }
            }
            $recorded = $this->contextFingerprint($apiKey, $terms);
            $candidate = $candidates[$recorded] ?? (count($candidates) === 1 ? reset($candidates) : null);
            if ($candidate === null) {
                throw new \RuntimeException('The corrected draft must have one matching dictionary for the original language pair. You can also restore the original DeepL glossary.');
            }
            // The first dictionary is the one the administrator selected for replacement.
            $replacement['dictionaries'][0] = $this->payload($candidate, $pair);
            $replacement['entries'] = $candidate->entries;
            unset($replacement['creationRejected']);
            $this->saveReplacement($apiKey, $glossaryId, $replacement);
            $terms = $candidate;
        }
        $checkId = $checkBinding === null ? null : static function (?string $id) use ($checkBinding, $terms, $pair): void {
            $checkBinding($terms, $pair, $id);
        };
        $this->completeReplacement($apiKey, $glossaryId, $replacement, $terms, $checkId);
        return $this->contextFingerprint($apiKey, $terms);
    }

    public function restoreReplacement(string $apiKey, int $glossaryId): void
    {
        $replacement = $this->replacementAfterDeletion($apiKey, $glossaryId);
        if (empty($replacement['original'])) {
            throw new \RuntimeException('No complete backup is available for this DeepL replacement.');
        }
        if (empty($replacement['restoring'])) {
            if ($this->findReplacement($apiKey, $replacement['name']) !== null) {
                throw new \RuntimeException('The replacement already exists at DeepL. Resume the replacement to verify it and finish.');
            }
            // Keep the new operation name across retries, including a lost response after creation.
            $replacement['name'] = 'AutoTranslate restored ' . bin2hex(random_bytes(16));
            $replacement['dictionaries'] = $replacement['original'];
            $replacement['restoring'] = true;
            unset($replacement['creationRejected']);
            $this->saveReplacement($apiKey, $glossaryId, $replacement);
        }
        $this->completeReplacement($apiKey, $glossaryId, $replacement, null);
        $this->forgetReplacement($apiKey, $glossaryId);
    }

    private function replacementAfterDeletion(string $apiKey, int $glossaryId): array
    {
        $replacement = $this->pendingReplacement($apiKey, $glossaryId);
        if ($replacement === null) {
            throw new \RuntimeException('There is no pending DeepL replacement for this glossary.');
        }
        if ($this->request($apiKey, 'GET', '/' . rawurlencode($replacement['previousId']), null, true) !== []) {
            $this->forgetReplacement($apiKey, $glossaryId);
            throw new \RuntimeException('The original DeepL glossary still exists. Compare and confirm the replacement again.');
        }
        return $replacement;
    }

    private function saveReplacement(string $apiKey, int $glossaryId, array $replacement): void
    {
        // TYPO3 stores serialized registry values in a MEDIUMBLOB on MySQL and MariaDB.
        if (strlen(serialize($replacement)) > 16777215) {
            throw new \RuntimeException('The DeepL glossary backup exceeds the storage limit for replacement.');
        }
        GeneralUtility::makeInstance(Registry::class)->set(self::REPLACEMENTS, $this->replacementKey($apiKey, $glossaryId), $replacement);
    }

    private function pairKey(array $pair): string
    {
        return strtolower($pair['source_lang'] . ':' . $pair['target_lang']);
    }

    public function forgetReplacement(string $apiKey, int $glossaryId): void
    {
        GeneralUtility::makeInstance(Registry::class)->remove(self::REPLACEMENTS, $this->replacementKey($apiKey, $glossaryId));
    }

    private function replacementKey(string $apiKey, int $glossaryId): string
    {
        return hash_hmac('sha256', (string)$glossaryId, $apiKey);
    }

    private function findReplacement(string $apiKey, string $name): ?array
    {
        $matches = array_values(array_filter($this->inventory($apiKey), static fn (array $candidate): bool => $candidate['name'] === $name));
        if (count($matches) > 1) {
            throw new \RuntimeException('DeepL returned several copies of the replacement glossary.');
        }
        return $matches[0] ?? null;
    }

    private function completeReplacement(string $apiKey, int $glossaryId, array $replacement, ?Terminology $terms, ?callable $checkId = null): void
    {
        $name = $replacement['name'];
        $dictionaries = $replacement['dictionaries'];
        $glossary = $this->findReplacement($apiKey, $name);
        if ($checkId !== null) {
            $checkId($glossary['glossary_id'] ?? null);
        }
        if ($glossary === null) {
            try {
                $glossary = $this->request($apiKey, 'POST', '', ['name' => $name, 'dictionaries' => $dictionaries]);
            } catch (\RuntimeException $error) {
                if (in_array($error->getCode(), [400, 413, 422], true)) {
                    $replacement['creationRejected'] = true;
                    $this->saveReplacement($apiKey, $glossaryId, $replacement);
                }
                throw $error;
            }
        }
        $id = $glossary['glossary_id'] ?? '';
        if ($id === '' || ($glossary['name'] ?? '') !== $name || count($glossary['dictionaries'] ?? []) !== count($dictionaries)) {
            throw new \RuntimeException('DeepL has not confirmed the replacement glossary.');
        }
        foreach ($dictionaries as $dictionary) {
            $pair = ['source_lang' => $dictionary['source_lang'], 'target_lang' => $dictionary['target_lang']];
            if ($this->entryMap($this->dictionaryEntries($apiKey, $id, $pair)) !== $this->entryMap($dictionary['entries'])) {
                throw new \RuntimeException('The replacement DeepL glossary contains different entries.');
            }
        }

        $previousId = $replacement['previousId'];
        $connection = $this->pool->getConnectionForTable(self::TABLE);
        $connection->transactional(function () use ($connection, $previousId, $replacement, $apiKey, $terms, $id): void {
            $pair = $terms === null ? [] : ($replacement['pair'] ?? $this->pair($terms));
            if ($terms !== null) {
                $this->removeStaleBindings($previousId, $pair, $terms);
            }
            $connection->update(self::TABLE, ['remote_id' => $id], ['remote_id' => $previousId]);
            if ($terms !== null) {
                $this->bind($apiKey, $terms, $id, $pair);
            }
        });
    }

    /** The caller holds the publication lock until publication and any cleanup have finished. */
    public function withPublicationPreparation(callable $publish, ?string $selectedGlossaryId = null): array
    {
        $published = false;
        return $this->withPreparation(static function () use ($publish, &$published): array {
            $result = $publish();
            $published = true;
            return $result;
        }, static function () use (&$published): bool {
            return $published;
        }, [], false, $selectedGlossaryId);
    }

    /** The caller holds the publication lock until the site change and any cleanup have finished. */
    public function withSitePreparation(callable $change, callable $persisted)
    {
        return $this->withPreparation($change, $persisted);
    }

    private function withPreparation(
        callable $change, callable $persisted, array $ignore = [], bool $restoreReusedBindings = true, ?string $selectedGlossaryId = null
    ) {
        $this->preparation = [
            'bindings' => [], 'verified' => [], 'created' => [], 'createdIds' => [], 'uncertain' => [],
            'ignore' => $ignore, 'restoreReusedBindings' => $restoreReusedBindings, 'selectedGlossaryId' => $selectedGlossaryId,
        ];
        $failure = null;
        try {
            return $change();
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            $preparation = $this->preparation;
            $this->preparation = null;
            try {
                $result = $persisted();
                if (is_array($result)) {
                    $this->finishPartialRename($preparation, $result);
                } elseif ($result) {
                    $this->forgetConfirmedSiteCreations($preparation);
                } elseif ($preparation['bindings'] !== [] || $preparation['created'] !== [] || $preparation['uncertain'] !== []) {
                    $this->rollBackSitePreparation($preparation, []);
                }
            } catch (\Throwable $error) {
                $message = $failure === null ? '' : $failure->getMessage() . ' ';
                throw new \RuntimeException($message . $error->getMessage(), 0, $failure ?? $error);
            }
        }
    }

    private function finishPartialRename(array $preparation, array $rename): void
    {
        try {
            $plan = $rename['plan']();
            $this->rollBackSitePreparation($preparation, $plan['retainedBindings']);
            $prepared = false;
            $this->withPreparation(static function () use ($plan, $preparation, &$prepared): void {
                $plan['prepare']($preparation['verified']);
                $prepared = true;
            }, static function () use (&$prepared): bool {
                return $prepared;
            }, array_fill_keys(array_column($preparation['created'], 2), true));
        } catch (\Throwable $error) {
            $rename['revert']();
            $this->rollBackSitePreparation($preparation, []);
            throw new \RuntimeException('The site rename was reverted because its DeepL glossaries could not be prepared. ' . $error->getMessage(), 0, $error);
        }
        $this->forgetConfirmedSiteCreations($preparation);
    }

    private function forgetConfirmedSiteCreations(array $preparation): void
    {
        foreach ($preparation['created'] as [$apiKey, , $name]) {
            if (isset($this->pendingSiteCreations($apiKey)[$name])) {
                $this->setPendingSiteCreation($apiKey, $name, false);
            }
        }
    }

    private function rollBackSitePreparation(array $preparation, array $retainedBindings): void
    {
        $connection = $this->pool->getConnectionForTable(self::TABLE);
        $bindings = array_diff_key($preparation['bindings'], array_fill_keys($retainedBindings, true));
        $connection->transactional(function () use ($connection, $bindings): void {
            foreach ($bindings as $fingerprint => $original) {
                $criteria = ['fingerprint' => $fingerprint];
                $connection->delete(self::TABLE, $criteria);
                if ($original !== false) {
                    $connection->insert(self::TABLE, $original);
                }
            }
        });

        $remaining = [];
        foreach (array_reverse($preparation['created']) as [$apiKey, $id, $name]) {
            if (!isset($this->pendingSiteCreations($apiKey)[$name])) {
                continue;
            }
            if ($connection->count('*', self::TABLE, ['remote_id' => $id]) !== 0) {
                continue;
            }
            try {
                $this->request($apiKey, 'DELETE', '/' . rawurlencode($id), null, true);
                $this->setPendingSiteCreation($apiKey, $name, false);
            } catch (\RuntimeException | \JsonException $error) {
                $remaining[] = $id;
            }
        }
        foreach ($preparation['uncertain'] as $apiKey => $attempted) {
            // Earlier pending work is reconciled before a new POST, outside this rollback.
            $names = array_intersect_key($this->pendingSiteCreations($apiKey), $attempted);
            $this->reconcileSiteCreations($apiKey, $names, $preparation['selectedGlossaryId']);
        }
        if ($remaining !== []) {
            throw new \RuntimeException(sprintf(
                'DeepL could not clean up the new glossaries from the failed site change: %s.',
                implode(', ', $remaining)
            ));
        }
    }

    private function pendingSiteCreations(string $apiKey): array
    {
        return GeneralUtility::makeInstance(Registry::class)->get(self::PENDING_CREATIONS, hash('sha256', $apiKey), []);
    }

    /** @param bool|string $pending Whether the POST is pending, or the confirmed glossary ID. */
    private function setPendingSiteCreation(string $apiKey, string $name, $pending): void
    {
        $names = $this->pendingSiteCreations($apiKey);
        if ($pending) {
            $names[$name] = $pending;
        } else {
            unset($names[$name]);
        }
        GeneralUtility::makeInstance(Registry::class)->set(self::PENDING_CREATIONS, hash('sha256', $apiKey), $names);
    }

    private function reconcileSiteCreations(string $apiKey, array $names, ?string $selectedGlossaryId): bool
    {
        if ($names === []) {
            return false;
        }
        // Only POSTs with an unknown outcome need an inventory lookup.
        if (in_array(true, $names, true)) {
            foreach ($this->inventory($apiKey) as $id => $glossary) {
                $name = $glossary['name'] ?? '';
                if (($names[$name] ?? null) === true && is_string($id) && $id !== '' && $id !== $selectedGlossaryId) {
                    $this->setPendingSiteCreation($apiKey, $name, $id);
                    $names[$name] = $id;
                }
            }
        }
        $removed = false;
        $connection = $this->pool->getConnectionForTable(self::TABLE);
        foreach ($names as $name => $id) {
            if (!is_string($id) || $id === $selectedGlossaryId) {
                continue;
            }
            // Another request may have adopted the glossary since the failed cleanup.
            if ($connection->count('*', self::TABLE, ['remote_id' => $id]) === 0
                && !$this->isLinkedToWebVision($id) && $this->replacementBlock($id) === '') {
                $this->request($apiKey, 'DELETE', '/' . rawurlencode($id), null, true);
                $removed = true;
            }
            $this->setPendingSiteCreation($apiKey, $name, false);
        }
        return $removed;
    }

    private function createForPreparation(string $apiKey, string $name, array $dictionary, array $inventory): array
    {
        if ($this->preparation === null) {
            return $this->request($apiKey, 'POST', '', [
                'name' => $name, 'dictionaries' => [$dictionary],
            ], false, count($inventory));
        }

        // A unique name lets cleanup identify this POST even if DeepL never returns its glossary ID.
        $this->setPendingSiteCreation($apiKey, $name, true);
        $this->preparation['uncertain'][$apiKey][$name] = true;
        try {
            $glossary = $this->request($apiKey, 'POST', '', [
                'name' => $name, 'dictionaries' => [$dictionary],
            ], false, count($inventory));
        } catch (\RuntimeException $error) {
            $status = $error->getCode();
            if ($status >= 400 && $status < 500 && $status !== 408) {
                $this->setPendingSiteCreation($apiKey, $name, false);
                unset($this->preparation['uncertain'][$apiKey][$name]);
            }
            throw $error;
        }

        $id = $glossary['glossary_id'] ?? '';
        if (($glossary['name'] ?? '') === $name && is_string($id) && $id !== '' && !isset($inventory[$id])
            && $id !== $this->preparation['selectedGlossaryId']) {
            $this->preparation['created'][] = [$apiKey, $id, $name];
            $this->preparation['createdIds'][$apiKey][$id] = true;
            $this->setPendingSiteCreation($apiKey, $name, $id);
            unset($this->preparation['uncertain'][$apiKey][$name]);
        }
        return $glossary;
    }

    /**
     * The optional check receives the glossary ID (null when new) and the dictionary's language pair.
     * Tracked operations hold the publication lock through creation and cleanup.
     */
    public function prepare(string $apiKey, Terminology $terms, ?callable $checkId = null): string
    {
        $name = 'AutoTranslate ' . $this->fingerprint($apiKey, $terms);
        $stored = $this->boundId($apiKey, $terms);
        if ($stored !== '') {
            $remote = $this->request($apiKey, 'GET', '/' . rawurlencode($stored), null, true);
            if ($remote !== []) {
                $comparison = $this->compare($apiKey, $remote, $terms);
                if ($comparison['matches']) {
                    $this->checkPreparedBinding($apiKey, $terms, $comparison['pair'], $stored, $stored, $checkId);
                    $this->bind($apiKey, $terms, $stored, $comparison['pair']);
                    return $stored;
                }
                throw new \RuntimeException('The linked DeepL dictionary differs from AutoTranslate. Compare and synchronize it in the Glossaries module.');
            }
        }

        // A timed-out POST may have completed. Reconcile our deterministic name before creating again.
        $inventory = $this->inventory($apiKey);
        $matching = array_values(array_filter($inventory, static fn (array $glossary): bool =>
            ($glossary['name'] ?? '') === $name
        ));
        if (count($matching) > 1) {
            throw new \RuntimeException('DeepL has multiple glossaries for this AutoTranslate revision. Resolve the duplicate resources before publishing.');
        }
        $pair = $this->pair($terms);
        if ($matching !== []) {
            $glossary = $matching[0];
            $comparison = $this->compare($apiKey, $glossary, $terms);
            if (!$comparison['matches']) {
                throw new \RuntimeException('The DeepL dictionary differs from this publication. Compare and synchronize it in the Glossaries module.');
            }
            $pair = $comparison['pair'];
            $this->checkPreparedBinding($apiKey, $terms, $pair, $glossary['glossary_id'], $stored, $checkId);
        } else {
            $this->checkPreparedBinding($apiKey, $terms, $pair, null, $stored, $checkId);
            $dictionary = $this->payload($terms);
            if ($this->preparation !== null) {
                $ignore = array_fill_keys(array_column($this->preparation['created'], 2), true) + $this->preparation['ignore'];
                $pending = array_diff_key($this->pendingSiteCreations($apiKey), $ignore);
                if ($this->reconcileSiteCreations($apiKey, $pending, $this->preparation['selectedGlossaryId'])) {
                    $inventory = $this->inventory($apiKey);
                }
                $name .= ' ' . bin2hex(random_bytes(16));
            }
            $glossary = $this->createForPreparation($apiKey, $name, $dictionary, $inventory);
            if (($glossary['name'] ?? '') !== $name || ($glossary['ready'] ?? true) === false
                || (int)($this->dictionary($glossary, $this->pair($terms))['entry_count'] ?? -1) !== count($terms->entries)
            ) {
                throw new \RuntimeException('DeepL has not confirmed the expected AutoTranslate glossary dictionary.');
            }
        }
        $id = $glossary['glossary_id'] ?? '';
        $this->bind($apiKey, $terms, $id, $pair);
        return $id;
    }

    private function checkPreparedBinding(string $apiKey, Terminology $terms, array $pair, ?string $id, string $previousId, ?callable $checkId): void
    {
        $fingerprint = $this->fingerprint($apiKey, $terms, $pair['target_lang']);
        if ($fingerprint !== $this->contextFingerprint($apiKey, $terms)) {
            // Keep a different shared binding when a regional dictionary falls back to the base pair.
            // If preparation started from the shared binding, it may recover that same missing resource.
            $sharedId = $this->pool->getConnectionForTable(self::TABLE)->select(
                ['remote_id'], self::TABLE, ['fingerprint' => $fingerprint]
            )->fetchOne();
            if ($sharedId !== false && $sharedId !== '' && $sharedId !== $id && $sharedId !== $previousId) {
                throw new \RuntimeException(
                    'This language variant would replace a shared DeepL dictionary. Compare and synchronize it in the Glossaries module first.'
                );
            }
        }
        if ($checkId !== null) {
            $checkId($id, $pair);
        }
    }

    public function compare(string $apiKey, array $glossary, Terminology $terms): array
    {
        $pairs = $this->translationPairs($terms->sourceLanguage, $terms->targetLanguage);
        $dictionary = $this->matchingDictionary($glossary, $pairs);
        $pair = $this->pair($terms);
        $blocked = '';
        if ($dictionary !== null) {
            $pair = ['source_lang' => $dictionary['source_lang'], 'target_lang' => $dictionary['target_lang']];
        } else {
            foreach ($glossary['dictionaries'] ?? [] as $existing) {
                $target = TerminologyResolver::language($existing['target_lang']);
                if ($target !== $pair['target_lang']
                    && TerminologyResolver::baseLanguage($target) === $pair['target_lang']) {
                    if (count($pairs) === 1) {
                        $blocked = 'DeepL cannot add a base language dictionary to a glossary that already uses regional variants of that language.';
                    }
                    $pair = $pairs[0];
                    break;
                }
            }
        }
        $local = $this->entryMap($this->tsv($terms));
        $id = $glossary['glossary_id'];
        $previousEntries = $dictionary === null ? null : $this->dictionaryEntries($apiKey, $id, $pair);
        $remote = $previousEntries === null ? [] : $this->entryMap($previousEntries);
        $differences = [];
        foreach (array_diff_assoc($local, $remote) + array_diff_key($remote, $local) as $source => $value) {
            $differences[] = ['source' => $source, 'local' => $local[$source] ?? '', 'remote' => $remote[$source] ?? ''];
        }
        return [
            'matches' => $dictionary !== null && $local === $remote,
            'exists' => $dictionary !== null,
            'previousEntries' => $previousEntries,
            'differences' => $differences,
            'pair' => $pair,
            'blocked' => $blocked,
            'fingerprint' => $this->comparisonFingerprint($apiKey, $terms, $glossary, $pair, $dictionary !== null, $remote),
        ];
    }

    private function comparisonFingerprint(
        string $apiKey, Terminology $terms, array $glossary, array $pair, bool $exists, array $remote
    ): string {
        return hash('sha256', serialize([
            $this->contextFingerprint($apiKey, $terms),
            $this->pairKey($pair),
            $glossary['glossary_id'],
            $glossary['name'],
            $exists,
            $remote,
        ]));
    }

    /** @param list<array{string, Terminology}> $active */
    public function synchronizationBlock(string $id, Terminology $terms, array $active, array $comparison): string
    {
        if (!$comparison['matches']) {
            $pair = $comparison['pair'];
            $checksum = $this->dictionaryChecksum($terms);
            foreach ($active as [$otherKey, $otherTerms]) {
                if (!in_array(array_map('strtolower', $pair), $this->translationPairs($otherTerms->sourceLanguage, $otherTerms->targetLanguage), true)) {
                    continue;
                }
                $binding = $this->boundDictionary($otherKey, $otherTerms);
                if (($binding['remote_id'] ?? '') === $id
                    && $this->pairKey($binding) === $this->pairKey($pair)
                    && $this->dictionaryChecksum($otherTerms) !== $checksum
                ) {
                    return 'Another AutoTranslate page context needs a different dictionary for this language pair. Choose a different glossary.';
                }
            }
        }
        return '';
    }

    public function isLinkedToWebVision(string $id): bool
    {
        $table = 'tx_deepltranslate_glossary';
        return ExtensionManagementUtility::isLoaded('deepltranslate_glossary')
            && $this->pool->getConnectionForTable($table)->count('*', $table, ['glossary_id' => $id, 'deleted' => 0]) > 0;
    }

    public function replacementBlock(string $id): string
    {
        $assignments = [];
        foreach (GeneralUtility::makeInstance(SiteFinder::class)->getAllSites(false) as $site) {
            foreach ($site->getConfiguration()['languages'] ?? [] as $language) {
                if (in_array($id, self::selectedIds($language[self::SITE_LANGUAGE_FIELD] ?? null), true)) {
                    $assignments[] = sprintf('%s [%d]', $site->getIdentifier(), $language['languageId']);
                }
            }
        }
        return $assignments === [] ? '' : sprintf(
            'This glossary is selected in Site Configuration for %s. Remove these assignments or select a different glossary before replacing it.',
            implode(', ', $assignments)
        );
    }

    public function hasPendingSynchronizationRestoration(string $id, array $pair): bool
    {
        return $this->pendingSynchronizationRestoration($id, $pair) !== null;
    }

    private function pendingSynchronizationRestoration(string $id, array $pair): ?array
    {
        return GeneralUtility::makeInstance(Registry::class)->get(
            self::SYNCHRONIZATION_RESTORATIONS, $this->synchronizationRestorationKey($id, $pair)
        );
    }

    private function synchronizationRestorationKey(string $id, array $pair): string
    {
        return hash('sha256', $id . ':' . $this->pairKey($pair));
    }

    /** Caller holds the publication lock and has confirmed the selected glossary and dictionary. */
    public function resumeSynchronizationRestoration(string $apiKey, array $glossary, array $comparison): bool
    {
        $id = $glossary['glossary_id'];
        $pair = $comparison['pair'];
        $pending = $this->pendingSynchronizationRestoration($id, $pair);
        if ($pending === null) {
            return false;
        }
        $current = $comparison['previousEntries'];
        $previous = $pending['entries'];
        if ($this->synchronizationEntriesRevision($current) !== $this->synchronizationEntriesRevision($previous)) {
            if ($this->synchronizationEntriesRevision($current) !== $pending['appliedRevision']) {
                throw new \RuntimeException('The DeepL dictionary changed again while restoration was pending. The backup has been kept.');
            }
            $this->restoreSynchronizedDictionary($apiKey, $id, $pair, $previous);
        }
        GeneralUtility::makeInstance(Registry::class)->remove(
            self::SYNCHRONIZATION_RESTORATIONS, $this->synchronizationRestorationKey($id, $pair)
        );
        return true;
    }

    private function synchronizationEntriesRevision(?string $entries): ?string
    {
        return $entries === null ? null : hash('sha256', serialize($this->entryMap($entries)));
    }

    /** Caller holds the publication lock and has revalidated the comparison and references. */
    public function synchronize(
        string $apiKey, array $glossary, Terminology $terms, array $comparison, ?callable $publish = null
    ): void
    {
        $this->assertCompatibleComparison($comparison);
        $id = $glossary['glossary_id'];
        $pair = $comparison['pair'];
        if ($this->hasPendingSynchronizationRestoration($id, $pair)) {
            throw new \RuntimeException('Restore the previous DeepL dictionary before synchronizing again.');
        }
        $registry = GeneralUtility::makeInstance(Registry::class);
        $key = $this->synchronizationRestorationKey($id, $pair);
        $backup = null;
        $backupSaved = false;
        if (!$comparison['matches']) {
            $payload = $this->payload($terms, $pair);
            $backup = [
                'entries' => $comparison['previousEntries'],
                'appliedRevision' => $this->synchronizationEntriesRevision($payload['entries']),
            ];
            if ($publish !== null) {
                // Refuse to change DeepL until a failed local publication can be recovered.
                $registry->set(self::SYNCHRONIZATION_RESTORATIONS, $key, $backup);
                $backupSaved = true;
            }
            try {
                $result = $this->request($apiKey, 'PUT', '/' . rawurlencode($id) . '/dictionaries', $payload);
            } catch (\RuntimeException $error) {
                $status = $error->getCode();
                if ($backupSaved && $status >= 400 && $status < 500 && $status !== 408) {
                    $registry->remove(self::SYNCHRONIZATION_RESTORATIONS, $key);
                }
                throw $error;
            }
            if ((int)($this->dictionary(['dictionaries' => [$result]], $pair)['entry_count'] ?? -1) !== count($terms->entries)) {
                throw new \RuntimeException('DeepL has not confirmed the synchronized dictionary. Compare the entries again.');
            }
        }

        try {
            // Keep the selected dictionary's bindings and the published terms in the same local transaction.
            $connection = $this->pool->getConnectionForTable(self::TABLE);
            $connection->transactional(function () use ($apiKey, $terms, $id, $pair, $publish, $registry, $key, $backupSaved): void {
                $this->removeStaleBindings($id, $pair, $terms);
                $this->bind($apiKey, $terms, $id, $pair);
                if ($publish !== null) {
                    $publish();
                }
                if ($backupSaved) {
                    $registry->remove(self::SYNCHRONIZATION_RESTORATIONS, $key);
                }
            });
        } catch (\Throwable $error) {
            if ($backup !== null) {
                try {
                    if (!$backupSaved) {
                        $registry->set(self::SYNCHRONIZATION_RESTORATIONS, $key, $backup);
                    }
                    $this->restoreSynchronizedDictionary($apiKey, $id, $pair, $comparison['previousEntries']);
                    $registry->remove(self::SYNCHRONIZATION_RESTORATIONS, $key);
                } catch (\Throwable $restoreError) {
                    throw new \RuntimeException(
                        $error->getMessage() . ' DeepL could not restore the previous dictionary. Compare the glossary and confirm restoration to retry. ' . $restoreError->getMessage(),
                        0,
                        $error
                    );
                }
            }
            throw $error;
        }
    }

    private function restoreSynchronizedDictionary(string $apiKey, string $id, array $pair, ?string $previousEntries): void
    {
        $path = '/' . rawurlencode($id) . '/dictionaries';
        if ($previousEntries === null) {
            $this->request($apiKey, 'DELETE', $path . '?' . http_build_query($pair), null, true);
            $glossary = $this->glossary($apiKey, $id);
            if ($glossary === null || $this->dictionary($glossary, $pair) !== null) {
                throw new \RuntimeException('DeepL has not confirmed the removal of the added dictionary from the selected glossary.');
            }
            return;
        }
        $result = $this->request($apiKey, 'PUT', $path, $pair + ['entries_format' => 'tsv', 'entries' => $previousEntries]);
        if ((int)($this->dictionary(['dictionaries' => [$result]], $pair)['entry_count'] ?? -1) !== count($this->entryMap($previousEntries))
            || $this->entryMap($this->dictionaryEntries($apiKey, $id, $pair)) !== $this->entryMap($previousEntries)) {
            throw new \RuntimeException('DeepL has not confirmed the restored dictionary.');
        }
    }

    private function removeStaleBindings(string $id, array $pair, Terminology $terms): void
    {
        $criteria = ['remote_id' => $id] + array_map('strtolower', $pair);
        $query = $this->pool->getQueryBuilderForTable(self::TABLE);
        $query->delete(self::TABLE);
        foreach ($criteria as $field => $value) {
            $query->andWhere($query->expr()->eq($field, $query->createNamedParameter($value)));
        }
        $query->andWhere($query->expr()->neq('dictionary_checksum', $query->createNamedParameter($this->dictionaryChecksum($terms))));
        $query->andWhere($query->expr()->neq('dictionary_checksum', $query->createNamedParameter('')));
        $query->executeStatement();
    }

    private function assertCompatibleComparison(array $comparison): void
    {
        if ($comparison['blocked'] !== '') {
            throw new \RuntimeException($comparison['blocked']);
        }
    }

    private function bind(string $apiKey, Terminology $terms, string $id, array $pair): void
    {
        if ($id === '') {
            throw new \RuntimeException('DeepL did not return a glossary ID.');
        }
        $connection = $this->pool->getConnectionForTable(self::TABLE);
        $criteria = ['fingerprint' => $this->fingerprint($apiKey, $terms, $pair['target_lang'])];
        $exact = $this->contextFingerprint($apiKey, $terms);
        if ($this->preparation !== null) {
            $restoreBinding = $this->preparation['restoreReusedBindings'] || isset($this->preparation['createdIds'][$apiKey][$id]);
            foreach (array_unique([$criteria['fingerprint'], $exact]) as $fingerprint) {
                if ($restoreBinding) {
                    $this->preparation['bindings'][$fingerprint] ??= $connection->select(
                        ['*'], self::TABLE, ['fingerprint' => $fingerprint]
                    )->fetchAssociative();
                } else {
                    // A publication keeps bindings to reused glossaries even if a later combination fails.
                    unset($this->preparation['bindings'][$fingerprint]);
                }
            }
        }
        $data = ['remote_id' => $id, 'dictionary_checksum' => $this->dictionaryChecksum($terms)] + array_map('strtolower', $pair);
        if ($connection->count('*', self::TABLE, $criteria) === 0) {
            $connection->insert(self::TABLE, $criteria + $data);
        } else {
            $connection->update(self::TABLE, $data, $criteria);
        }
        if ($exact !== $criteria['fingerprint']) {
            $connection->delete(self::TABLE, ['fingerprint' => $exact]);
        }
        if ($this->preparation !== null) {
            $this->preparation['verified'][$exact] = $id;
        }
    }

    private function pair(Terminology $terms): array
    {
        return [
            'source_lang' => TerminologyResolver::baseLanguage($terms->sourceLanguage),
            'target_lang' => TerminologyResolver::baseLanguage($terms->targetLanguage),
        ];
    }

    private function dictionary(array $glossary, array $pair): ?array
    {
        foreach ($glossary['dictionaries'] ?? [] as $dictionary) {
            if (strtolower($dictionary['source_lang'] ?? '') === strtolower($pair['source_lang'])
                && strtolower($dictionary['target_lang'] ?? '') === strtolower($pair['target_lang'])) {
                return $dictionary;
            }
        }
        return null;
    }

    private function dictionaryEntries(string $apiKey, string $id, array $pair): string
    {
        $result = $this->request($apiKey, 'GET', '/' . rawurlencode($id) . '/entries?' . http_build_query($pair));
        $dictionary = $this->dictionary($result, $pair);
        if (!isset($dictionary['entries']) || ($dictionary['entries_format'] ?? '') !== 'tsv') {
            throw new \RuntimeException('DeepL did not return the entries for the selected language pair.');
        }
        return $dictionary['entries'];
    }

    private function payload(Terminology $terms, ?array $pair = null): array
    {
        return ($pair ?? $this->pair($terms)) + ['entries_format' => 'tsv', 'entries' => $this->tsv($terms)];
    }

    private function entryMap(string $tsv): array
    {
        $entries = [];
        foreach (explode("\n", rtrim($tsv, "\r\n")) as $line) {
            if ($line === '') {
                continue;
            }
            $columns = explode("\t", rtrim($line, "\r"));
            if (count($columns) !== 2 || array_key_exists($columns[0], $entries)) {
                throw new \RuntimeException('DeepL returned glossary entries in an unexpected format.');
            }
            $entries[$columns[0]] = $columns[1];
        }
        ksort($entries, SORT_STRING);
        return $entries;
    }

    private function dictionaryChecksum(Terminology $terms): string
    {
        return hash('sha256', serialize($this->entryMap($this->tsv($terms))));
    }

    public function contextFingerprint(string $apiKey, Terminology $terms): string
    {
        return $this->fingerprint($apiKey, $terms, $terms->targetLanguage);
    }

    public function fingerprint(string $apiKey, Terminology $terms, ?string $target = null): string
    {
        return hash_hmac('sha256', serialize([
            DeeplApiHelper::endpoint($apiKey),
            TerminologyResolver::baseLanguage($terms->sourceLanguage),
            $target === null ? TerminologyResolver::baseLanguage($terms->targetLanguage) : TerminologyResolver::language($target),
            $terms->entries,
        ]), (string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '') . $apiKey);
    }

    private function request(
        string $apiKey, string $method, string $path = '', ?array $payload = null, bool $allowMissing = false, ?int $existing = null
    ): array
    {
        if ($apiKey === '') {
            throw new \RuntimeException('Configure a DeepL API key before publishing an AutoTranslate glossary.');
        }
        $options = [
            'headers' => ['Authorization' => 'DeepL-Auth-Key ' . $apiKey],
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 30,
        ];
        if ($payload !== null) {
            $options['json'] = $payload;
        }
        try {
            $url = DeeplApiHelper::endpoint($apiKey) . '/v3/glossaries' . $path;
            $response = $method === 'GET'
                ? DeeplApiHelper::requestWithBackoff($this->requests, $url, $method, $options)
                : $this->requests->request($url, $method, $options);
        } catch (\Exception $error) {
            throw new \RuntimeException('The DeepL glossary request failed. Check the connection and compare the remote state before retrying.');
        }
        $status = $response->getStatusCode();
        if ($status === 204 || ($allowMissing && $status === 404)) {
            return [];
        }
        if ($status < 200 || $status >= 300) {
            $body = json_decode((string)$response->getBody(), true);
            $message = sprintf('DeepL rejected the glossary request (HTTP %d).', $status);
            if ($status === 456) {
                $message .= ' A DeepL quota was reached.';
                if ($existing !== null) {
                    $message .= sprintf(' Glossaries visible to this API key: %d. Compare an existing glossary to reuse it.', $existing);
                }
            }
            if (is_string($body['message'] ?? null)) {
                $detail = str_replace($apiKey, '[redacted]', $body['message']);
                $message .= ' ' . mb_substr(trim(preg_replace('/[\p{C}]+/u', ' ', $detail) ?? ''), 0, 300);
            }
            throw new \RuntimeException($message, $status);
        }
        return json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function tsv(Terminology $terms): string
    {
        $lines = [];
        foreach ($terms->entries as $entry) {
            if (strlen($entry['source']) > 1024 || strlen($entry['target']) > 1024) {
                throw new \RuntimeException('DeepL glossary terms are limited to 1024 UTF-8 bytes.');
            }
            $lines[] = $entry['source'] . "\t" . $entry['target'];
        }
        $tsv = implode("\n", $lines);
        if (strlen($tsv) > 10 * 1024 * 1024) {
            throw new \RuntimeException('The effective DeepL glossary dictionary exceeds 10 MiB.');
        }
        return $tsv;
    }
}
