<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Tests\Unit\Service;

use DeepL\TextResult;
use DeepL\Translator;
use PHPUnit\Framework\TestCase;
use ThieleUndKlose\Autotranslate\Service\TranslationCacheService;
use ThieleUndKlose\Autotranslate\Translation\DeepLTranslationProvider;
use ThieleUndKlose\Autotranslate\Translation\TranslatedText;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Unit tests for TranslationCacheService serialization.
 *
 * Issue #94 occurred when cached translations were discarded after a second
 * roundtrip because their restored objects failed the result type check.
 *
 * @see https://github.com/thieleundklose/tk-typo3-autotranslate/issues/94
 */
final class TranslationCacheServiceTest extends TestCase
{
    private TranslationCacheService $service;
    private \ReflectionClass $reflection;
    private \ReflectionMethod $serialize;
    private \ReflectionMethod $unserialize;
    private \ReflectionProperty $cacheProperty;

    protected function setUp(): void
    {
        $this->reflection = new \ReflectionClass(TranslationCacheService::class);
        $this->service = $this->reflection->newInstanceWithoutConstructor();

        $this->serialize = $this->reflection->getMethod('serializeTextResults');
        if (PHP_VERSION_ID < 80100) {
            $this->serialize->setAccessible(true);
        }

        $this->unserialize = $this->reflection->getMethod('unserializeTextResults');
        $this->cacheProperty = $this->reflection->getProperty('cache');
        if (PHP_VERSION_ID < 80100) {
            $this->unserialize->setAccessible(true);
            $this->cacheProperty->setAccessible(true);
        }
    }

    /**
     * Verifies that a single serialize → unserialize roundtrip preserves
     * the translated text, detected source language, and billed characters.
     */
    public function testSingleRoundtripPreservesData(): void
    {
        $original = [
            new TranslatedText('Hallo Welt', 'de', 10, 'quality_optimized'),
            new TranslatedText('Bonjour le monde', 'fr', 16),
        ];

        $serialized = $this->serialize->invoke($this->service, $original);
        $unserialized = $this->unserialize->invoke($this->service, $serialized);

        self::assertSame('Hallo Welt', $unserialized[0]->text);
        self::assertSame('de', $unserialized[0]->detectedSourceLang);
        self::assertSame(10, $unserialized[0]->billedCharacters);
        self::assertSame('quality_optimized', $unserialized[0]->modelTypeUsed);

        self::assertSame('Bonjour le monde', $unserialized[1]->text);
        self::assertSame('fr', $unserialized[1]->detectedSourceLang);
        self::assertSame(16, $unserialized[1]->billedCharacters);
    }

    /**
     * Verifies that a double roundtrip (serialize → unserialize → serialize
     * → unserialize) preserves all data. This is the exact scenario that
     * triggered issue #94: partial cache hits are unserialized, then mixed
     * with fresh TranslatedText objects and re-serialized as a complete cache entry.
     *
     * Without the fix, the second serialize() converts the anonymous class
     * objects from the first unserialize() to null (instanceof TranslatedText fails).
     */
    public function testDoubleRoundtripPreservesData(): void
    {
        $original = [
            new TranslatedText('Hello World', 'en', 11),
            new TranslatedText('Bonjour', 'fr', 7),
        ];

        // First roundtrip
        $serialized1 = $this->serialize->invoke($this->service, $original);
        $unserialized1 = $this->unserialize->invoke($this->service, $serialized1);

        // Second roundtrip (this is where the bug manifests)
        $serialized2 = $this->serialize->invoke($this->service, $unserialized1);
        $unserialized2 = $this->unserialize->invoke($this->service, $serialized2);

        self::assertNotNull($serialized2[0], 'Re-serialized entry must not be null');
        self::assertNotNull($serialized2[1], 'Re-serialized entry must not be null');

        self::assertSame('Hello World', $serialized2[0]['text']);
        self::assertSame('Bonjour', $serialized2[1]['text']);

        self::assertSame('Hello World', $unserialized2[0]->text);
        self::assertSame('Bonjour', $unserialized2[1]->text);
    }

    /**
     * Verifies that null values in the result array are preserved through
     * the roundtrip. Null entries represent translation failures and must
     * remain null, not be converted to empty TranslatedText objects.
     */
    public function testNullValuesArePreservedThroughRoundtrip(): void
    {
        $original = [
            new TranslatedText('Hello', 'en', 5),
            null,
            new TranslatedText('World', 'en', 5),
        ];

        $serialized = $this->serialize->invoke($this->service, $original);
        $unserialized = $this->unserialize->invoke($this->service, $serialized);

        self::assertNotNull($unserialized[0]);
        self::assertSame('Hello', $unserialized[0]->text);
        self::assertNull($unserialized[1], 'Null entries must remain null');
        self::assertNotNull($unserialized[2]);
        self::assertSame('World', $unserialized[2]->text);
    }

    /**
     * Restored results must qualify for re-serialization after a cache hit.
     */
    public function testUnserializedResultsAreTranslatedTextInstances(): void
    {
        $original = [new TranslatedText('Test', 'en', 4)];

        $serialized = $this->serialize->invoke($this->service, $original);
        $unserialized = $this->unserialize->invoke($this->service, $serialized);

        self::assertInstanceOf(TranslatedText::class, $unserialized[0]);
    }

    public function testMalformedCachedTranslationIsReturnedAsCacheMiss(): void
    {
        $cache = $this->createMock(FrontendInterface::class);
        $cache->expects(self::once())->method('has')->with('cache-key')->willReturn(true);
        $cache->expects(self::once())->method('get')->with('cache-key')->willReturn([
            0 => [
                'text' => 'Bonjour',
                'detected_source_lang' => '',
                'billed_characters' => 7,
            ],
        ]);

        $this->cacheProperty->setValue($this->service, $cache);

        self::assertNull($this->service->getCachedTranslation('cache-key'));
    }

    public function testDeepLProviderCanReadExistingCacheEntries(): void
    {
        $legacyKey = 'translation_' . md5(serialize([
            'texts' => ['Hello'],
            'source' => 'EN',
            'target' => 'DE',
            'options' => ['split_sentences' => true],
        ]));
        $cache = $this->createMock(FrontendInterface::class);
        $cache->expects(self::once())->method('has')->with($legacyKey)->willReturn(true);
        $cache->expects(self::once())->method('get')->with($legacyKey)->willReturn([
            ['text' => 'Hallo', 'detected_source_lang' => 'EN', 'billed_characters' => 5, 'model_type_used' => null],
        ]);
        $this->cacheProperty->setValue($this->service, $cache);
        $client = $this->createMock(Translator::class);
        $client->expects(self::never())->method('translateText');

        $result = $this->service->translate(new DeepLTranslationProvider($client), ['Hello'], 'EN', 'DE');
        self::assertSame('Hallo', $result[0]->text);
        self::assertSame(5, $result[0]->billedCharacters);
    }

    public function testPublicCacheMethodsStillAcceptAndReturnDeepLResults(): void
    {
        $key = $this->service->generateCacheKey(['Hello'], 'EN', 'DE', []);
        $stored = [['text' => 'Hallo', 'detected_source_lang' => 'en', 'billed_characters' => 5, 'model_type_used' => null]];
        $cache = $this->createMock(FrontendInterface::class);
        $cache->expects(self::once())->method('set')->with($key, $stored, ['autotranslate'], 86400);
        $cache->method('has')->willReturnCallback(static fn (string $candidate): bool => $candidate === $key);
        $cache->method('get')->willReturn($stored);
        $this->cacheProperty->setValue($this->service, $cache);

        $this->service->setCachedTranslation($key, [new TextResult('Hallo', 'EN', 5)]);

        self::assertInstanceOf(TextResult::class, $this->service->getCachedTranslation($key)[0]);
        $partial = $this->service->getPartialCacheHits(['Hello'], 'EN', 'DE', []);
        self::assertInstanceOf(TextResult::class, $partial['cached'][0]);
        self::assertSame('Hallo', $partial['cached'][0]->text);
    }

    public function testProviderMustReturnOneResultPerInput(): void
    {
        $provider = $this->createStub(TranslationProviderInterface::class);
        $provider->method('translate')->willReturn([new TranslatedText('Hallo')]);

        $this->expectException(\UnexpectedValueException::class);
        $this->service->translate($provider, ['Hello', 'World'], 'EN', 'DE');
    }
}
