<?php
declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Service;

use DeepL\TextResult;
use Psr\Log\LoggerInterface;
use ThieleUndKlose\Autotranslate\Translation\DeepLTranslationProvider;
use ThieleUndKlose\Autotranslate\Translation\GlossaryTranslationProviderInterface;
use ThieleUndKlose\Autotranslate\Translation\TranslatedText;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;
use ThieleUndKlose\Autotranslate\Utility\LogUtility;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class TranslationCacheService
{
    private ?FrontendInterface $cache = null;

    public function __construct()
    {
        try {
            $caching = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('autotranslate', 'caching');
        } catch (\Exception $e) {
            $caching = false;
        }

        if ($caching) {
            $this->cache = GeneralUtility::makeInstance(CacheManager::class)->getCache('autotranslate_cache');
        } else {
            $this->cache = null;
        }
    }

    /**
     * Reuse cached results and translate missing texts in their original order.
     *
     * @param list<string> $texts
     * @param (callable(): bool)|null $beforeTranslate Runs on a cache miss. Returning false skips the request and returns no results.
     * @return list<TranslatedText>
     * @throws \UnexpectedValueException If the provider returns an invalid batch.
     */
    public function translate(
        TranslationProviderInterface $provider,
        array $texts,
        ?string $sourceLanguage,
        string $targetLanguage,
        bool $html = false,
        ?string $glossaryId = null,
        ?LoggerInterface $logger = null,
        ?callable $beforeTranslate = null
    ): array {
        if ($texts === []) {
            return [];
        }

        // Keep the existing DeepL cache keys valid. Each provider sets its own request options.
        $options = ['split_sentences' => true];
        if ($html) {
            $options['tag_handling'] = 'html';
        }
        $usesDeepL = $provider instanceof DeepLTranslationProvider;
        if (!$usesDeepL) {
            $options['provider'] = [get_class($provider), $provider->getCacheIdentifier()];
        }
        if ($glossaryId !== null && $provider instanceof GlossaryTranslationProviderInterface) {
            $options['glossary'] = $glossaryId;
            $provider = $provider->withGlossary($glossaryId);
        }

        $readCache = fn (string $key): ?array => $this->getCachedProviderResults($key, !$usesDeepL);
        $cacheKey = $this->generateCacheKey($texts, $sourceLanguage, $targetLanguage, $options);
        $cached = $readCache($cacheKey);
        if ($cached !== null && array_values($cached) === $cached && count($cached) === count($texts)) {
            if ($logger !== null) {
                LogUtility::log($logger, 'Complete cache hit for {count} texts', ['count' => count($texts)]);
            }
            return $cached;
        }

        $partial = $this->findPartialCacheHits($texts, $sourceLanguage, $targetLanguage, $options, $readCache);
        $results = $partial['cached'];
        if ($partial['uncached'] !== []) {
            if ($beforeTranslate !== null && $beforeTranslate() === false) {
                return [];
            }

            if ($logger !== null) {
                LogUtility::log($logger, 'Translating {uncached} texts, {cached} from cache', [
                    'uncached' => count($partial['uncached']),
                    'cached' => count($results),
                ]);
            }

            $fresh = $provider->translate($partial['uncached'], $sourceLanguage, $targetLanguage, $html);
            if (array_values($fresh) !== $fresh || count($fresh) !== count($partial['uncached'])) {
                throw new \UnexpectedValueException('The translation provider must return one result per input text.');
            }
            foreach ($fresh as $index => $result) {
                if (!$result instanceof TranslatedText) {
                    throw new \UnexpectedValueException('The translation provider must return TranslatedText results.');
                }
                $results[$partial['mapping'][$index]] = $result;
            }
            $this->cacheIndividualTranslations($partial['uncached'], $fresh, $sourceLanguage, $targetLanguage, $options);
        }

        ksort($results);
        $this->setCachedTranslation($cacheKey, $results);
        return $results;
    }

    public static function getLanguageList(string $identifier, \Closure $load): array
    {
        try {
            $cache = GeneralUtility::makeInstance(CacheManager::class)->getCache('autotranslate');
        } catch (NoSuchCacheException $error) {
            return $load();
        }

        if ($cache->has($identifier)) {
            $entries = $cache->get($identifier);
            if (is_array($entries)) {
                return $entries;
            }
        }

        $entries = $load();
        $cache->set($identifier, $entries, [], 86400 * 7);
        return $entries;
    }

    /**
     * Generates cache key for translation request
     */
    public function generateCacheKey(array $toTranslate, ?string $sourceLang, string $targetLang, array $options): string
    {
        $cacheData = [
            'texts' => $toTranslate,
            'source' => $sourceLang,
            'target' => $targetLang,
            'options' => $this->normalizeOptions($options)
        ];

        return 'translation_' . md5(serialize($cacheData));
    }

    /**
     * Read cached results in the DeepL SDK format for existing callers.
     *
     * @return array<array-key, TextResult>|null
     */
    public function getCachedTranslation(string $cacheKey): ?array
    {
        $results = $this->getCachedProviderResults($cacheKey, false);
        if ($results === null) {
            return null;
        }

        return array_map(static fn (TranslatedText $result): TextResult => new TextResult(
            $result->text,
            $result->detectedSourceLang,
            $result->billedCharacters ?? 0,
            $result->modelTypeUsed
        ), $results);
    }

    private function getCachedProviderResults(string $cacheKey, bool $allowMissingSourceLanguage): ?array
    {
        if ($this->cache === null || !$this->cache->has($cacheKey)) {
            return null;
        }

        $cached = $this->cache->get($cacheKey);
        if (!is_array($cached)) {
            return null;
        }

        $results = $this->unserializeTextResults($cached);
        foreach ($results as $result) {
            if (!$result instanceof TranslatedText || (!$allowMissingSourceLanguage && $result->detectedSourceLang === null)) {
                return null;
            }
        }

        return $results;
    }

    /**
     * @param array<array-key, TextResult|TranslatedText|null> $textResults
     */
    public function setCachedTranslation(string $cacheKey, array $textResults, int $lifetime = 86400): void
    {
        if ($this->cache === null) {
            return; // Cache disabled - do nothing
        }

        $serialized = $this->serializeTextResults($textResults);
        $this->cache->set($cacheKey, $serialized, ['autotranslate'], $lifetime);
    }

    /**
     * Cache hits use the original input keys. Each entry in mapping links a
     * missing text's offset in uncached to its original input key.
     *
     * @param array<array-key, string> $toTranslate
     * @return array{
     *     cached: array<array-key, TextResult>,
     *     uncached: array<array-key, string>,
     *     mapping: list<array-key>
     * }
     */
    public function getPartialCacheHits(array $toTranslate, ?string $sourceLang, string $targetLang, array $options): array
    {
        return $this->findPartialCacheHits(
            $toTranslate,
            $sourceLang,
            $targetLang,
            $options,
            fn (string $key): ?array => $this->getCachedTranslation($key)
        );
    }

    private function findPartialCacheHits(array $toTranslate, ?string $sourceLang, string $targetLang, array $options, \Closure $readCache): array
    {
        if ($this->cache === null) {
            // Cache disabled - all texts must be translated
            return [
                'cached' => [],
                'uncached' => $toTranslate,
                'mapping' => array_keys($toTranslate)
            ];
        }

        $cachedResults = [];
        $uncachedTexts = [];
        $indexMapping = [];

        foreach ($toTranslate as $index => $text) {
            $singleTextKey = $this->generateCacheKey([$text], $sourceLang, $targetLang, $options);

            $cached = $readCache($singleTextKey);
            if (isset($cached[0])) {
                $cachedResults[$index] = $cached[0];
            } else {
                $uncachedTexts[] = $text;
                $indexMapping[count($uncachedTexts) - 1] = $index;
            }
        }

        return [
            'cached' => $cachedResults,
            'uncached' => $uncachedTexts,
            'mapping' => $indexMapping
        ];
    }

    /**
     * Cache individual text translations
     */
    public function cacheIndividualTranslations(array $texts, array $results, ?string $sourceLang, string $targetLang, array $options): void
    {
        if ($this->cache === null) {
            return; // Cache disabled - do nothing
        }

        foreach ($texts as $index => $text) {
            if (isset($results[$index])) {
                $singleTextKey = $this->generateCacheKey([$text], $sourceLang, $targetLang, $options);
                $this->setCachedTranslation($singleTextKey, [$results[$index]]);
            }
        }
    }

    /**
     * Normalize options for consistent caching
     */
    private function normalizeOptions(array $options): array
    {
        // Remove volatile options that shouldn't affect caching
        $normalized = $options;
        unset($normalized['timeout']); // timeout shouldn't affect translation result

        // Sort to ensure consistent cache keys
        ksort($normalized);
        return $normalized;
    }

    /**
     * Preserve the existing stored representation of translated texts.
     */
    private function serializeTextResults(array $textResults): array
    {
        $serialized = [];
        foreach ($textResults as $index => $result) {
            if ($result instanceof TranslatedText || $result instanceof TextResult) {
                $serialized[$index] = [
                    'text' => $result->text,
                    'detected_source_lang' => $result->detectedSourceLang ?? null,
                    'billed_characters' => $result->billedCharacters ?? null,
                    'model_type_used' => $result->modelTypeUsed ?? null
                ];
            } else {
                // Preserve array structure - store null or invalid entries
                $serialized[$index] = null;
            }
        }
        return $serialized;
    }

    /**
     * Restore translated texts from stored data.
     */
    private function unserializeTextResults(array $cached): array
    {
        $results = [];
        foreach ($cached as $index => $data) {
            if ($data === null) {
                // Preserve null values to maintain array structure
                $results[$index] = null;
                continue;
            }

            if (!is_array($data) || !isset($data['text']) || !is_string($data['text'])) {
                $results[$index] = null;
                continue;
            }

            $detectedSourceLang = $data['detected_source_lang'] ?? null;
            if ($detectedSourceLang !== null && (!is_string($detectedSourceLang) || trim($detectedSourceLang) === '')) {
                $results[$index] = null;
                continue;
            }

            $modelTypeUsed = $data['model_type_used'] ?? null;
            $results[$index] = new TranslatedText(
                $data['text'],
                $detectedSourceLang,
                isset($data['billed_characters']) ? (int)$data['billed_characters'] : null,
                is_string($modelTypeUsed) && $modelTypeUsed !== '' ? $modelTypeUsed : null
            );
        }
        return $results;
    }

    /**
     * Clear all cached translations
     */
    public function clearCache(): bool
    {
        if ($this->cache === null) {
            return false; // Cache disabled - nothing to clear
        }

        try {
            $this->cache->flush();
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

   /**
     * Get number of cached translation entries
     */
    public function getCacheEntryCount(): int
    {
        if ($this->cache === null) {
            return 0; // Cache disabled - no entries
        }

        try {
            // Get cache backend to access raw cache data
            $backend = $this->cache->getBackend();

            // Check if backend supports tagging (most modern backends do)
            if ($backend instanceof \TYPO3\CMS\Core\Cache\Backend\TaggableBackendInterface) {
                $identifiers = $backend->findIdentifiersByTag('autotranslate');
                return count($identifiers);
            }

            // Fallback for FileBackend: count cache files
            if ($backend instanceof \TYPO3\CMS\Core\Cache\Backend\FileBackend) {
                $cacheDirectory = $backend->getCacheDirectory();
                if (is_dir($cacheDirectory)) {
                    $iterator = new \RecursiveIteratorIterator(
                        new \RecursiveDirectoryIterator($cacheDirectory, \RecursiveDirectoryIterator::SKIP_DOTS),
                        \RecursiveIteratorIterator::LEAVES_ONLY
                    );

                    $count = 0;
                    foreach ($iterator as $file) {
                        if ($file->isFile() && $file->getExtension() === 'cache') {
                            $count++;
                        }
                    }
                    return $count;
                }
            }

            return 0;
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Get cache statistics
     */
    public function getCacheStatistics(): array
    {
        if ($this->cache === null) {
            return [
                'enabled' => false,
                'entries' => 0,
                'backend' => null,
                'size' => 0,
                'size_formatted' => '0 B'
            ];
        }

        $backend = $this->cache->getBackend();
        $entryCount = $this->getCacheEntryCount();
        $cacheSize = $this->calculateCacheSize($backend);

        return [
            'enabled' => true,
            'entries' => $entryCount,
            'backend' => get_class($backend),
            'size' => $cacheSize,
            'size_formatted' => $this->formatBytes($cacheSize)
        ];
    }

    /**
     * Calculate cache size for different backends
     */
    private function calculateCacheSize($backend): int
    {
        $cacheSize = 0;

        try {
            if ($backend instanceof \TYPO3\CMS\Core\Cache\Backend\FileBackend) {
                // Try different approaches to get cache directory
                $cacheSize = $this->getFileBackendSize($backend);
            } elseif ($backend instanceof \TYPO3\CMS\Core\Cache\Backend\SimpleFileBackend) {
                $cacheSize = $this->getSimpleFileBackendSize($backend);
            }
            // For other backends (Redis, Database), size calculation is more complex
            // and might not be easily available
        } catch (\Exception $e) {
            // Fallback: estimate size based on entry count
            $cacheSize = $this->getCacheEntryCount() * 1024; // Rough estimate: 1KB per entry
        }

        return $cacheSize;
    }

    /**
     * Get size for FileBackend
     */
    private function getFileBackendSize($backend): int
    {
        $cacheSize = 0;

        try {
            // Try to access cache directory via reflection if getCacheDirectory is not public
            $reflection = new \ReflectionClass($backend);

            if ($reflection->hasMethod('getCacheDirectory') && $reflection->getMethod('getCacheDirectory')->isPublic()) {
                $cacheDirectory = $backend->getCacheDirectory();
            } elseif ($reflection->hasProperty('cacheDirectory')) {
                $property = $reflection->getProperty('cacheDirectory');
                $property->setAccessible(true);
                $cacheDirectory = $property->getValue($backend);
            } else {
                // Fallback: construct expected cache directory path
                $cacheDirectory = Environment::getVarPath() . '/cache/data/autotranslate_cache/';
            }

            if (is_dir($cacheDirectory)) {
                $cacheSize = $this->calculateDirectorySize($cacheDirectory);
            }
        } catch (\Exception $e) {
            // If reflection fails, estimate based on entry count
            $cacheSize = $this->getCacheEntryCount() * 1024;
        }

        return $cacheSize;
    }

    /**
     * Get size for SimpleFileBackend
     */
    private function getSimpleFileBackendSize($backend): int
    {
        try {
            // Similar approach for SimpleFileBackend
            $reflection = new \ReflectionClass($backend);

            if ($reflection->hasProperty('cacheDirectory')) {
                $property = $reflection->getProperty('cacheDirectory');
                $property->setAccessible(true);
                $cacheDirectory = $property->getValue($backend);

                if (is_dir($cacheDirectory)) {
                    return $this->calculateDirectorySize($cacheDirectory);
                }
            }
        } catch (\Exception $e) {
            // Fallback
        }

        return $this->getCacheEntryCount() * 1024;
    }

    /**
     * Calculate total size of directory
     */
    private function calculateDirectorySize(string $directory): int
    {
        $size = 0;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $fileSize = filesize($file->getPathname());
                    if ($fileSize !== false) {
                        $size += $fileSize;
                    }
                }
            }
        } catch (\Exception $e) {
            // Directory not accessible or other error
            $size = 0;
        }

        return $size;
    }

    /**
     * Format bytes to human readable format
     */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= pow(1024, $pow);

        return round($bytes, 2) . ' ' . $units[$pow];
    }

}
