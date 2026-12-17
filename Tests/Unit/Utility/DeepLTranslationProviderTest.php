<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Tests\Unit\Utility;

use DeepL\TextResult;
use DeepL\Translator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use ThieleUndKlose\Autotranslate\Service\GlossaryService;
use ThieleUndKlose\Autotranslate\Translation\DeepLTranslationProvider;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class DeepLTranslationProviderTest extends TestCase
{
    public function testFactoryUsesDeepLByDefault(): void
    {
        self::assertInstanceOf(DeepLTranslationProvider::class, TranslationProviderFactory::create('offline-test-key'));
        self::assertFalse(TranslationProviderFactory::checkConfiguration(null)['isValid']);
    }

    public function testMissingProviderServiceIsReportedWithoutDeepLFallback(): void
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'];
        $containerProperty = new \ReflectionProperty(GeneralUtility::class, 'container');
        if (PHP_VERSION_ID < 80100) {
            $containerProperty->setAccessible(true);
        }
        $previousContainer = $containerProperty->getValue();
        try {
            GeneralUtility::setContainer(new Container());
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass'] = 'MissingProvider';
            $details = TranslationProviderFactory::checkConfiguration(null);

            self::assertFalse($details['isValid']);
            self::assertStringContainsString('MissingProvider', $details['error']);
            $this->expectExceptionMessage('Translation provider "MissingProvider"');
            TranslationProviderFactory::create('offline-test-key');
        } finally {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
            $containerProperty->setValue(null, $previousContainer);
        }
    }

    public function testDeepLProviderPassesHtmlAndGlossaryOptionsToSdk(): void
    {
        $client = $this->createMock(Translator::class);
        $client->expects(self::once())->method('translateText')
            ->with(['<p>Hello</p>'], 'EN', 'DE', ['split_sentences' => true, 'tag_handling' => 'html', 'glossary' => 'demo-id'])
            ->willReturn([new TextResult('<p>Hallo</p>', 'EN', 5)]);

        $translation = (new DeepLTranslationProvider($client))->withGlossary('demo-id')
            ->translate(['<p>Hello</p>'], 'EN', 'DE', true)[0];

        self::assertSame('<p>Hallo</p>', $translation->text);
        self::assertSame(5, $translation->billedCharacters);
    }

    public function testGlossaryServiceStillAcceptsDeepLSdkClient(): void
    {
        $client = $this->createMock(Translator::class);
        $client->expects(self::once())->method('listGlossaries')->willReturn([]);

        self::assertNull((new GlossaryService())->getGlossary('EN', 'DE', 1, $client));
    }
}
