<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Tests\Functional\Utility;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ThieleUndKlose\Autotranslate\Domain\Model\BatchItem;
use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use ThieleUndKlose\Autotranslate\Middleware\SiteGlossarySelection;
use ThieleUndKlose\Autotranslate\Service\BatchTranslationService;
use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;
use ThieleUndKlose\Autotranslate\Service\TranslationCacheService;
use ThieleUndKlose\Autotranslate\Translation\Terminology;
use ThieleUndKlose\Autotranslate\Translation\TerminologyTranslationProviderInterface;
use ThieleUndKlose\Autotranslate\Translation\TranslatedText;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;
use ThieleUndKlose\Autotranslate\UserFunction\FormEngine\OriginalSiteIdentifier;
use ThieleUndKlose\Autotranslate\UserFunction\FormEngine\SiteConfigurationRevisionData;
use ThieleUndKlose\Autotranslate\Utility\DeeplApiHelper;
use ThieleUndKlose\Autotranslate\Utility\Records;
use ThieleUndKlose\Autotranslate\Utility\TranslationHelper;
use ThieleUndKlose\Autotranslate\Utility\Translator;
use TYPO3\CMS\Backend\Controller\SiteConfigurationController;
use TYPO3\CMS\Backend\Controller\SiteInlineAjaxController;
use TYPO3\CMS\Backend\Form\FormDataCompiler;
use TYPO3\CMS\Backend\Form\FormDataGroup\TcaDatabaseRecord;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use GuzzleHttp\Psr7\Response;

final class ManagedGlossaryTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'frontend'];
    protected array $testExtensionsToLoad = ['thieleundklose/autotranslate'];

    public function testPublicationMergesRootlineAndGlobalsWithoutEnteringNestedSites(): void
    {
        $provider = new RecordingTerminologyProvider();
        $service = $this->setUpGlossaries($provider);

        self::assertSame(['scopes' => 2, 'combinations' => 1, 'entries' => 2], $service->publish(10, true));
        self::assertSame([], $provider->prepared);
        $service->publish(10);
        $service->publish(11);
        $service->publish(12);
        $siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
        $outer = $siteFinder->getSiteByPageId(3);
        self::assertSame(
            ['Portal' => 'Portal', 'Service' => 'Support'],
            array_column($service->effectiveTerms($outer, 3, 1, 'EN', 'DE'), 'target', 'source')
        );
        self::assertSame(
            ['Portal' => 'Portal', 'Service' => 'Dienstleistung'],
            array_column($service->effectiveTerms($outer, 4, 1, 'EN', 'DE'), 'target', 'source')
        );
        self::assertSame([], $service->effectiveTerms($siteFinder->getSiteByPageId(5), 5, 1, 'EN', 'DE'));
    }

    public function testTranslationUsesPublishedTermsAndNewRevisionBypassesWarmCache(): void
    {
        $provider = new RecordingTerminologyProvider();
        $service = $this->setUpGlossaries($provider, null, 'autotranslate', [1 => 'ignored-by-custom-provider']);
        $service->publish(12);
        $translator = GeneralUtility::makeInstance(Translator::class, 3);
        $result = $translator->translateWithResult('tt_content', 31, null, '1');
        self::assertFalse($result->hasErrors(), $result->getErrorSummary());
        self::assertSame('Support', Records::getRecordTranslation('tt_content', 31, 1)['header']);

        $this->getConnectionPool()->getConnectionForTable(TerminologyRepository::ENTRY)->update(
            TerminologyRepository::ENTRY, ['target_term' => 'Kundendienst'], ['glossary' => 12]
        );
        $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 40, 'pid' => 3, 'CType' => 'text', 'header' => 'Service',
        ]);
        $translator->translateWithResult('tt_content', 40, null, '1');
        self::assertSame('Support', Records::getRecordTranslation('tt_content', 40, 1)['header']);

        $service->publish(12);
        $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 50, 'pid' => 3, 'CType' => 'text', 'header' => 'Service',
        ]);
        $translator->translateWithResult('tt_content', 50, null, '1');
        self::assertSame('Kundendienst', Records::getRecordTranslation('tt_content', 50, 1)['header']);
    }

    public function testTranslationContinuesWithoutGlossaryWhenConfiguredWebVisionIsInactive(): void
    {
        $service = $this->setUpGlossaries(new RecordingTerminologyProvider(), null, 'webvision');
        $service->publish(12);

        $result = GeneralUtility::makeInstance(Translator::class, 3)->translateWithResult('tt_content', 31, null, '1');
        self::assertFalse($result->hasErrors(), $result->getErrorSummary());
        self::assertSame('Service', Records::getRecordTranslation('tt_content', 31, 1)['header']);
    }

    public function testOlderSinglePairGlossaryGetsHeaderLanguagesOnPublication(): void
    {
        $service = $this->setUpGlossaries(new RecordingTerminologyProvider());
        $pool = $this->getConnectionPool();
        $connection = $pool->getConnectionForTable(TerminologyRepository::GLOSSARY);
        $connection->update(TerminologyRepository::GLOSSARY, ['source_language' => '', 'target_language' => ''], ['uid' => 12]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
            TerminologyRepository::ENTRY, ['source_language' => 'en', 'target_language' => 'de'], ['glossary' => 12]
        );

        $repository = new TerminologyRepository($pool);
        $service->publish(12, true);
        self::assertSame('', $repository->find(12)['target_language']);
        $service->publish(12);
        self::assertSame('en', $repository->find(12)['source_language']);
        self::assertSame('de', $repository->find(12)['target_language']);
        $connection->update(TerminologyRepository::GLOSSARY, ['target_language' => 'es'], ['uid' => 12]);
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId(3);
        self::assertSame(['Support'], array_column($service->effectiveTerms($site, 3, 1, 'EN', 'DE'), 'target'));
        $service->publish(12);
        self::assertSame([], $service->effectiveTerms($site, 3, 1, 'EN', 'DE'));
    }

    public function testGlossaryFormKeepsFormerSiteLanguageAndUsesRegisteredIcons(): void
    {
        $this->setUpGlossaries(new RecordingTerminologyProvider());
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->update(
            TerminologyRepository::GLOSSARY, ['target_language' => 'es-AR'], ['uid' => 12]
        );

        $group = GeneralUtility::makeInstance(TcaDatabaseRecord::class);
        $request = (new ServerRequest('https://example.test/typo3/record/edit'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $initial = ['command' => 'edit', 'tableName' => TerminologyRepository::GLOSSARY, 'vanillaUid' => 12];
        if ((new Typo3Version())->getMajorVersion() < 12) {
            $form = (new FormDataCompiler($group))->compile($initial);
        } else {
            $form = (new FormDataCompiler())->compile($initial + ['request' => $request], $group);
        }

        $config = $form['processedTca']['columns']['target_language']['config'];
        self::assertSame('selectSingle', $config['renderType']);
        self::assertSame(['es-AR'], $form['databaseRow']['target_language']);
        $options = [];
        foreach ($config['items'] as $item) {
            $options[$item['value'] ?? $item[1]] = [$item['icon'] ?? $item[2] ?? '', $item['group'] ?? $item[3] ?? ''];
        }
        self::assertSame(['flags-de', 'siteLanguages'], $options['de-de']);
        self::assertSame(['flags-us', 'siteLanguages'], $options['en-us']);
        self::assertSame(['flags-ar', 'otherLanguages'], $options['es-AR']);
        self::assertSame(['flags-jp', 'otherLanguages'], $options['ja']);
        self::assertArrayNotHasKey('ch', $options);
        $icons = GeneralUtility::makeInstance(IconFactory::class);
        self::assertSame('autotranslate-extension', $icons->getIconForRecord(TerminologyRepository::GLOSSARY, ['uid' => 12])->getIdentifier());
        self::assertSame('mimetypes-x-content-text', $icons->getIconForRecord(TerminologyRepository::ENTRY, ['uid' => 1])->getIdentifier());
    }

    public function testDeepLPublishesOneDictionaryAndReusesItForIdenticalVariants(): void
    {
        $resource = [];
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::exactly(4))->method('request')->willReturnCallback(
            static function (string $uri, string $method, array $options) use (&$resource): Response {
                self::assertStringStartsWith('https://api-free.deepl.com/v3/glossaries', $uri);
                self::assertSame('DeepL-Auth-Key example:fx', $options['headers']['Authorization']);
                if (str_contains($uri, '/entries?')) {
                    return new Response(200, [], json_encode(['dictionaries' => [[
                        'source_lang' => 'de', 'target_lang' => 'en', 'entries_format' => 'tsv',
                        'entries' => "Kundenportal\tcustomer portal",
                    ]]], JSON_THROW_ON_ERROR));
                }
                if ($method === 'POST') {
                    self::assertSame([[
                        'source_lang' => 'de', 'target_lang' => 'en',
                        'entries_format' => 'tsv', 'entries' => "Kundenportal\tcustomer portal",
                    ]], $options['json']['dictionaries']);
                    $resource = [
                        'name' => $options['json']['name'],
                        'glossary_id' => 'resource-id',
                        'dictionaries' => [['source_lang' => 'de', 'target_lang' => 'en', 'entry_count' => 1]],
                    ];
                    return new Response(201, [], json_encode($resource, JSON_THROW_ON_ERROR));
                }
                return new Response(200, [], json_encode(
                    $resource === [] ? ['glossaries' => []] : $resource, JSON_THROW_ON_ERROR
                ));
            }
        );
        $store = new DeepLTerminologyStore($this->getConnectionPool(), $requests);
        $entries = [['source' => 'Kundenportal', 'target' => 'customer portal']];
        $gb = new Terminology('DE', 'EN-GB', $entries);
        $us = new Terminology('DE', 'EN-US', $entries);
        $store->prepare('example:fx', $gb);
        $store->prepare('example:fx', $us);
        self::assertSame('resource-id', $store->getId('example:fx', $gb));
        self::assertSame('resource-id', $store->getId('example:fx', $us));
        $this->expectException(\RuntimeException::class);
        $store->getId('different-account:fx', $us);
    }

    public function testTranslationCombinesSelectedAndPublishedDeepLGlossariesPerLanguage(): void
    {
        $translations = [];
        $reads = [];
        $remote = ['glossary_id' => 'published', 'name' => 'Help', 'dictionaries' => [[
            'source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1,
        ]]];
        $edition = "Service\tDienst";
        $existingName = '';
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use ($remote, &$existingName, &$edition, &$translations, &$reads): Response {
            self::assertSame('DeepL-Auth-Key example:fx', $options['headers']['Authorization']);
            if ($uri === 'https://api-free.deepl.com/v2/translate') {
                self::assertSame('POST', $method);
                $translations[] = $options['json'];
                return new Response(200, [], json_encode(['translations' => [[
                    'text' => 'Translated Service', 'detected_source_language' => 'EN', 'billed_characters' => 7,
                ]]], JSON_THROW_ON_ERROR));
            }
            if ($uri === 'https://api-free.deepl.com/v3/glossaries') {
                self::assertSame('GET', $method);
                return new Response(200, [], json_encode(['glossaries' => [['name' => $existingName] + $remote]], JSON_THROW_ON_ERROR));
            }
            if (preg_match('~/v3/glossaries/([^/]+)/entries\\?source_lang=en&target_lang=(de|fr)$~D', $uri, $match)) {
                [, $id, $target] = $match;
                $reads[] = [$id, $target];
                self::assertSame($id === 'french' ? 'fr' : 'de', $target);
                $entries = $id === 'published' ? "Service\tSupport" : $edition;
                return new Response(200, [], json_encode(['dictionaries' => [[
                    'source_lang' => 'en', 'target_lang' => $target, 'entries_format' => 'tsv', 'entries' => $entries,
                ]]], JSON_THROW_ON_ERROR));
            }
            self::fail('Unexpected DeepL request: ' . $uri);
        });
        $store = new DeepLTerminologyStore($this->getConnectionPool(), $requests);
        $existingName = 'AutoTranslate ' . $store->fingerprint('example:fx', new Terminology('EN', 'DE', [
            ['source' => 'Service', 'target' => 'Support'],
        ]));
        GeneralUtility::getContainer()->set(RequestFactory::class, $requests);
        $service = $this->setUpGlossaries(null, $store, 'autotranslate', [
            1 => 'one,two,published,three,four,published',
            2 => ['french'],
        ]);
        $service->publish(12);
        $reads = [];

        $this->withValidDeepLStatus(function () use (&$translations, &$reads, &$edition): void {
            $translator = GeneralUtility::makeInstance(Translator::class, 3);
            $result = $translator->translateWithResult('tt_content', 31, null, '1,2');
            self::assertFalse($result->hasErrors(), $result->getErrorSummary());
            self::assertSame('Translated Service', Records::getRecordTranslation('tt_content', 31, 1)['header']);
            self::assertSame('Translated Service', Records::getRecordTranslation('tt_content', 31, 2)['header']);
            self::assertSame(['one', 'two', 'published', 'three', 'four'], $translations[0]['glossary_ids']);
            self::assertSame(['french'], $translations[1]['glossary_ids']);
            self::assertSame(['DE', 'FR'], array_column($translations, 'target_lang'));
            self::assertSame(['EN', 'EN'], array_column($translations, 'source_lang'));
            self::assertArrayNotHasKey('glossary_id', $translations[0]);
            self::assertCount(6, $reads);

            $edition = "Service\tKundendienst";
            $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
                'uid' => 50, 'pid' => 3, 'CType' => 'text', 'header' => 'Service',
            ]);
            $retry = $translator->translateWithResult('tt_content', 50, null, '1');
            self::assertFalse($retry->hasErrors(), $retry->getErrorSummary());
            self::assertCount(3, $translations);

            $translator->siteLanguages[1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = 'one,two,three,four,five';
            $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
                'uid' => 60, 'pid' => 3, 'CType' => 'text', 'header' => 'Service',
            ]);
            $tooMany = $translator->translateWithResult('tt_content', 60, null, '1');
            self::assertStringContainsString('This translation would use 6', $tooMany->getErrorSummary());
            self::assertEmpty(Records::getRecordTranslation('tt_content', 60, 1));
            self::assertCount(3, $translations);
            self::assertCount(11, $reads);
        });
    }

    public function testTranslationRejectsDeepLGlossaryWithoutMatchingDirection(): void
    {
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::once())->method('request')->willReturnCallback(static function (
            string $uri, string $method
        ): Response {
            self::assertSame('GET', $method);
            self::assertStringEndsWith('/reverse/entries?source_lang=en&target_lang=de', $uri);
            return new Response(200, [], json_encode(['dictionaries' => [[
                'source_lang' => 'de', 'target_lang' => 'en', 'entries_format' => 'tsv', 'entries' => "Dienst\tService",
            ]]], JSON_THROW_ON_ERROR));
        });
        $this->setUpGlossaries(null, new DeepLTerminologyStore($this->getConnectionPool(), $requests), 'autotranslate', [
            1 => 'reverse',
        ]);
        $translator = GeneralUtility::makeInstance(Translator::class, 3);
        $result = $translator->translateWithResult('tt_content', 31, null, '1');
        self::assertStringContainsString('DeepL glossary reverse is unavailable for en → de', $result->getErrorSummary());
        self::assertEmpty(Records::getRecordTranslation('tt_content', 31, 1));
    }

    public function testRegionalTranslationUsesExactAndBaseDictionariesAndRetriesTemporaryErrors(): void
    {
        $entriesAttempts = 0;
        $translationAttempts = 0;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$entriesAttempts, &$translationAttempts): Response {
            $path = parse_url($uri, PHP_URL_PATH);
            if ($method === 'POST') {
                self::assertSame('/v2/translate', $path);
                self::assertSame('DE-CH', $options['json']['target_lang']);
                self::assertSame('1', $options['json']['split_sentences']);
                self::assertSame(['swiss', 'german'], $options['json']['glossary_ids']);
                if (++$translationAttempts <= 2) {
                    return new Response($translationAttempts === 1 ? 429 : 503, ['Retry-After' => '0']);
                }
                return new Response(200, [], '{"translations":[{"text":"Kundendienst","detected_source_language":"EN"}]}');
            }

            [, , , $id] = explode('/', $path);
            $target = $id === 'swiss' ? 'de-CH' : 'de';
            $dictionary = ['source_lang' => 'en', 'target_lang' => $target];
            if (str_ends_with($path, '/entries')) {
                self::assertStringEndsWith('source_lang=en&target_lang=' . $target, $uri);
                if (++$entriesAttempts === 1) {
                    return new Response(429, ['Retry-After' => '0']);
                }
                $dictionary += ['entries_format' => 'tsv', 'entries' => "Service\tKundendienst"];
            }
            return new Response(200, [], json_encode(['glossary_id' => $id, 'dictionaries' => [$dictionary]], JSON_THROW_ON_ERROR));
        });
        GeneralUtility::getContainer()->set(RequestFactory::class, $requests);
        $this->setUpGlossaries(
            null, new DeepLTerminologyStore($this->getConnectionPool(), $requests),
            'autotranslate', [1 => 'swiss,german'], [1 => 'DE-CH']
        );
        $this->withValidDeepLStatus(function () use (&$entriesAttempts, &$translationAttempts): void {
            $result = GeneralUtility::makeInstance(Translator::class, 3)->translateWithResult('tt_content', 31, null, '1');
            self::assertFalse($result->hasErrors(), $result->getErrorSummary());
            self::assertSame('Kundendienst', Records::getRecordTranslation('tt_content', 31, 1)['header']);
            self::assertSame(3, $entriesAttempts);
            self::assertSame(3, $translationAttempts);
        });
    }

    public function testBatchChecksTheSameDeepLGlossaryOnceForItsContentRecords(): void
    {
        $reads = 0;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$reads): Response {
            if ($method === 'GET') {
                self::assertStringEndsWith('/german/entries?source_lang=en&target_lang=de', $uri);
                ++$reads;
                return new Response(200, [], json_encode(['dictionaries' => [[
                    'source_lang' => 'en', 'target_lang' => 'de', 'entries_format' => 'tsv', 'entries' => "Service\tDienst",
                ]]], JSON_THROW_ON_ERROR));
            }
            return new Response(200, [], json_encode(['translations' => array_map(static fn (string $text): array => [
                'text' => 'Translated ' . $text, 'detected_source_language' => 'EN',
            ], $options['json']['text'])], JSON_THROW_ON_ERROR));
        });
        GeneralUtility::getContainer()->set(RequestFactory::class, $requests);
        $this->setUpGlossaries(null, new DeepLTerminologyStore($this->getConnectionPool(), $requests), 'autotranslate', [1 => 'german']);
        $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 40, 'pid' => 3, 'CType' => 'text', 'header' => 'Service',
        ]);
        $this->withValidDeepLStatus(function () use (&$reads): void {
            $item = new BatchItem();
            $item->setPid(3);
            $item->setSysLanguageUid(1);
            $item->setMode(Translator::TRANSLATE_MODE_CREATE_ONLY);
            $service = GeneralUtility::makeInstance(BatchTranslationService::class);
            self::assertTrue($service->translate($item), (string)$item->getError());
            self::assertSame('Translated Service', Records::getRecordTranslation('tt_content', 31, 1)['header']);
            self::assertSame('Translated Service', Records::getRecordTranslation('tt_content', 40, 1)['header']);
            self::assertSame(1, $reads);
        });
    }

    public function testSiteConfigurationSelectsAndSavesDeepLGlossariesPerLanguage(): void
    {
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ): Response {
            self::assertSame('https://api-free.deepl.com/v3/glossaries', $uri);
            self::assertSame('GET', $method);
            self::assertSame('DeepL-Auth-Key example:fx', $options['headers']['Authorization']);
            $glossaries = [
                ['name' => 'Help in German', 'glossary_id' => 'german', 'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de-CH']]],
                ['name' => 'Other German terms', 'glossary_id' => 'more-german', 'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de']]],
                ['name' => 'Germany only', 'glossary_id' => 'germany-only', 'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de-DE']]],
                ['name' => 'Help in French', 'glossary_id' => 'french', 'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'fr']]],
                ['name' => 'Reverse only', 'glossary_id' => 'reverse', 'dictionaries' => [['source_lang' => 'de', 'target_lang' => 'en']]],
            ];
            foreach (['one', 'two', 'three', 'four', 'five'] as $id) {
                $glossaries[] = ['name' => $id, 'glossary_id' => $id, 'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de']]];
            }
            return new Response(200, [], json_encode(['glossaries' => $glossaries], JSON_THROW_ON_ERROR));
        });
        $this->setUpGlossaries(null, new DeepLTerminologyStore($this->getConnectionPool(), $requests), 'autotranslate', [
            1 => ['german', 'missing'],
            2 => 'french',
        ], [1 => 'DE-CH']);
        $this->withValidDeepLStatus(function (): void {
            TranslationCacheService::getLanguageList('deepl_source_languages_' . md5('example:fx'), static fn (): array => [['English', 'EN']]);
            TranslationCacheService::getLanguageList('deepl_target_languages_' . md5('example:fx'), static fn (): array => [
                ['German (CH)', 'DE-CH'], ['German (DE)', 'DE-DE'], ['French', 'FR'],
            ]);
            $legacy = (new Typo3Version())->getMajorVersion() < 12;
            $router = GeneralUtility::makeInstance(Router::class);
            $route = $router->getRouteCollection()->get($legacy ? 'site_configuration' : 'site_configuration.edit');
            $request = (new ServerRequest('https://example.test/typo3' . $route->getPath(), 'GET'))
                ->withQueryParams(['site' => 'main', 'action' => 'edit'])
                ->withAttribute('route', $route)
                ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
            $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
            $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
            $GLOBALS['TYPO3_REQUEST'] = $request;
            $previous = $_REQUEST;
            $_REQUEST['site'] = 'main';
            try {
                $controller = GeneralUtility::makeInstance(SiteConfigurationController::class);
                $editResponse = $legacy ? $controller->handleRequest($request) : $controller->editAction($request);
                self::assertSame(200, $editResponse->getStatusCode());
                self::assertStringContainsString(
                    'name="' . OriginalSiteIdentifier::FIELD . '" value="main"',
                    (string)$editResponse->getBody()
                );
                $revision = $this->siteRevision('main');
                self::assertStringContainsString(
                    'name="' . OriginalSiteIdentifier::REVISION_FIELD . '" value="' . $revision . '"',
                    (string)$editResponse->getBody()
                );

                // Site languages load their fields by AJAX when expanded.
                $config = json_encode([
                    'type' => 'siteLanguage', 'foreign_table' => 'site_language', 'foreign_field' => 'languageId',
                    'originalReturnUrl' => '/typo3' . $route->getPath(),
                    'appearance' => ['collapseAll' => true],
                ], JSON_THROW_ON_ERROR);
                $context = json_encode([
                    'config' => $config,
                    'hmac' => class_exists(HashService::class)
                        ? GeneralUtility::makeInstance(HashService::class)->hmac($config, 'InlineContext')
                        : GeneralUtility::hmac($config, 'InlineContext'),
                ], JSON_THROW_ON_ERROR);
                $inline = GeneralUtility::makeInstance(SiteInlineAjaxController::class);
                $ajaxRoute = $router->getRouteCollection()->get('ajax_site_configuration_inline_details');
                unset($_REQUEST['site']);
                foreach ([1 => 'German (german)', 2 => 'French (french)'] as $languageId => $glossaryLabel) {
                    $ajaxRequest = $request->withMethod('POST')->withAttribute('route', $ajaxRoute)
                        ->withQueryParams([])->withParsedBody(['ajax' => [
                            'data-0-site-1-languages-site_language-' . $languageId,
                            'context' => $context,
                        ]]);
                    $GLOBALS['TYPO3_REQUEST'] = $ajaxRequest;
                    $response = $inline->openInlineChildAction($ajaxRequest);
                    $html = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['data'];
                    self::assertTrue(str_contains($html, 'Existing DeepL glossaries'), 'Glossary selector missing');
                    self::assertTrue(str_contains($html, 'Help in ' . $glossaryLabel), 'Glossary for selected language missing');
                    self::assertFalse(str_contains($html, 'Reverse only'));
                    self::assertFalse(str_contains($html, 'Germany only'));
                    self::assertSame($languageId === 1, str_contains($html, 'missing · Currently unavailable for this language pair'));
                    self::assertFalse(str_contains($html, $languageId === 1 ? 'Help in French' : 'Help in German'));
                    if ($languageId === 1) {
                        self::assertTrue(str_contains($html, 'Other German terms (more-german)'));
                        $field = 'data[site_language][1][' . DeepLTerminologyStore::SITE_LANGUAGE_FIELD . ']';
                        self::assertTrue(str_contains($html, 'name="' . $field . '" value="german,missing"'), 'YAML glossary selection was lost');
                    }
                }

                $sites = GeneralUtility::makeInstance(SiteFinder::class);
                $rows = $sites->getSiteByIdentifier('main')->getConfiguration()['languages'];
                $rows[1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = 'german,more-german';
                $saveRouteName = $legacy ? 'site_configuration' : 'site_configuration.save';
                $saveRoute = $router->match($router->getRouteCollection()->get($saveRouteName)->getPath());
                $saveRequest = $request->withMethod('POST')->withAttribute('route', $saveRoute)
                    ->withQueryParams(['site' => 'main', 'action' => 'save'])->withParsedBody([
                    'doSave' => 1, '_savedok' => 1,
                    OriginalSiteIdentifier::FIELD => 'main',
                    OriginalSiteIdentifier::REVISION_FIELD => $revision,
                    'data' => [
                        'site' => [1 => ['identifier' => 'main', 'languages' => '0,1,2', 'baseVariants' => '', 'errorHandling' => '']],
                        'site_language' => $rows,
                    ],
                ]);
                $handler = $this->siteConfigurationHandler();
                $middleware = new SiteGlossarySelection();
                $saveResponse = $middleware->process($saveRequest, $handler);
                self::assertTrue(in_array($saveResponse->getStatusCode(), [302, 303], true));
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame(['german', 'more-german'], $saved[1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);
                self::assertSame('french', $saved[2][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);

                $body = $saveRequest->getParsedBody();
                $body[OriginalSiteIdentifier::REVISION_FIELD] = $this->siteRevision('main');
                $field = DeepLTerminologyStore::SITE_LANGUAGE_FIELD;
                $differentPair = $body;
                $differentPair['data']['site_language'][1]['deeplTargetLang'] = 'DE-DE';
                $middleware->process($saveRequest->withParsedBody($differentPair), $handler);
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame('DE-CH', $saved[1]['deeplTargetLang']);
                self::assertSame(['german', 'more-german'], $saved[1][$field]);

                $differentPair['data']['site_language'][1][$field] = 'germany-only,more-german';
                $middleware->process($saveRequest->withParsedBody($differentPair), $handler);
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame('DE-DE', $saved[1]['deeplTargetLang']);
                self::assertSame(['germany-only', 'more-german'], $saved[1][$field]);

                $withVariant = $body;
                $withVariant[OriginalSiteIdentifier::REVISION_FIELD] = $this->siteRevision('main');
                $withVariant['data']['site'][1]['baseVariants'] = 'NEW123';
                $variant = ['base' => 'https://preview.example.test/', 'condition' => 'applicationContext == "Production"'];
                $withVariant['data']['site_base_variant']['NEW123'] = $variant;
                $middleware->process($saveRequest->withParsedBody($withVariant), $handler);
                self::assertSame([$variant], $sites->getAllSites(false)['main']->getConfiguration()['baseVariants']);

                $pool = $this->getConnectionPool();
                (new TerminologyRepository($pool))->publish(12, [[
                    'source_language' => 'en', 'target_language' => 'de', 'source_term' => 'Service', 'target_term' => 'Support',
                ]]);
                $store = GeneralUtility::makeInstance(DeepLTerminologyStore::class);
                $terms = new Terminology('EN', 'DE-CH', [['source' => 'Service', 'target' => 'Support']]);
                $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
                    'fingerprint' => $store->fingerprint('example:fx', $terms), 'remote_id' => 'german',
                    'source_lang' => 'en', 'target_lang' => 'de',
                ]);
                $body['data']['site_language'][1][$field] = 'one,two,three,four,five';
                $body[OriginalSiteIdentifier::REVISION_FIELD] = $this->siteRevision('main');
                $middleware->process($saveRequest->withParsedBody($body), $handler);
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame(['german', 'more-german'], $saved[1][$field]);

                $body['data']['site_language'][1][$field] = 'one,two,three,four,german';
                $middleware->process($saveRequest->withParsedBody($body), $handler);
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame(['one', 'two', 'three', 'four', 'german'], $saved[1][$field]);
                self::assertSame([], $sites->getAllSites(false)['main']->getConfiguration()['baseVariants'] ?? []);

                $body['data']['site_language'][1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = '';
                $body[OriginalSiteIdentifier::REVISION_FIELD] = $this->siteRevision('main');
                $middleware->process($saveRequest->withParsedBody($body), $handler);
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame([], $saved[1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);

                // French remains collapsed when German is removed from the site.
                $body['data']['site'][1]['languages'] = '0,2';
                $body[OriginalSiteIdentifier::REVISION_FIELD] = $this->siteRevision('main');
                unset($body['data']['site_language']);
                $middleware->process($saveRequest->withParsedBody($body), $handler);
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertCount(2, $saved);
                self::assertSame(2, (int)$saved[1]['languageId']);
                self::assertSame(['french'], $saved[1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);
            } finally {
                $_REQUEST = $previous;
                $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
            }
        });
    }

    public function testSynchronizationUpdatesOnlyTheMatchingRegionalDictionary(): void
    {
        $resource = [
            'glossary_id' => 'german', 'name' => 'Regional terms',
            'dictionaries' => [
                ['source_lang' => 'en', 'target_lang' => 'de-CH', 'entry_count' => 1],
                ['source_lang' => 'en', 'target_lang' => 'de-DE', 'entry_count' => 1],
            ],
        ];
        $entries = [['source' => 'dog', 'target' => 'Umschlag']];
        $terms = new Terminology('EN', 'DE-CH', $entries);
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::exactly(2))->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ): Response {
            if ($method === 'PUT') {
                self::assertStringEndsWith('/glossaries/german/dictionaries', $uri);
                self::assertSame('de-CH', $options['json']['target_lang']);
                self::assertSame("dog\tUmschlag", $options['json']['entries']);
                return new Response(200, [], '{"source_lang":"en","target_lang":"de-CH","entry_count":1}');
            }
            self::assertStringEndsWith('/entries?source_lang=en&target_lang=de-CH', $uri);
            return new Response(200, [], '{"dictionaries":[{"source_lang":"en","target_lang":"de-CH","entries_format":"tsv","entries":"dog\tHund"}]}');
        });
        $store = new DeepLTerminologyStore($this->getConnectionPool(), $requests);
        $comparison = $store->compare('example:fx', $resource, $terms);
        self::assertTrue($comparison['exists']);
        self::assertSame('Hund', $comparison['differences'][0]['remote']);
        $store->synchronize('example:fx', $resource, $terms, $comparison);
        self::assertSame('german', $store->getId('example:fx', $terms));
        self::assertSame('', $store->boundId('example:fx', new Terminology('EN', 'DE-DE', $entries)));
        $baseComparison = $store->compare('example:fx', $resource, new Terminology('EN', 'DE', $entries));
        self::assertStringContainsString('already uses regional variants', $baseComparison['blocked']);
    }

    public function testHidingPublishedGlossaryPreparesTheRemainingTermsBeforeSaving(): void
    {
        $this->assertGlossaryRemovalPreparesTheRemainingTerms(false);
    }

    public function testDeletingPublishedGlossaryPreparesTheRemainingTermsBeforeSaving(): void
    {
        $this->assertGlossaryRemovalPreparesTheRemainingTerms(true);
    }

    private function assertGlossaryRemovalPreparesTheRemainingTerms(bool $delete): void
    {
        $created = 0;
        $rejectPreparation = false;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$created, &$rejectPreparation): Response {
            if (str_ends_with($uri, '/glossaries/removed-remotely')) {
                self::assertSame('GET', $method);
                return new Response(404);
            }
            self::assertStringEndsWith('/v3/glossaries', $uri);
            if ($method === 'GET') {
                return new Response(200, [], '{"glossaries":[]}');
            }
            self::assertSame('POST', $method);
            if ($rejectPreparation) {
                return new Response(456);
            }
            $dictionary = $options['json']['dictionaries'][0];
            return new Response(201, [], json_encode([
                'glossary_id' => 'remote-' . ++$created,
                'name' => $options['json']['name'],
                'dictionaries' => [[
                    'source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => count(explode("\n", $dictionary['entries'])),
                ]],
            ], JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
            TerminologyRepository::ENTRY, ['source_term' => 'Account', 'target_term' => 'Konto'], ['glossary' => 12]
        );
        $service->publish(11);
        $service->publish(12);
        self::assertSame('remote-2', $store->getId('example:fx', $service->effectiveTerminology(3, 1, 'EN', 'DE')));

        $table = TerminologyRepository::GLOSSARY;
        $repository = new TerminologyRepository($pool);
        $remaining = new Terminology('EN', 'DE', [['source' => 'Account', 'target' => 'Konto']]);
        $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
            'fingerprint' => $store->fingerprint('example:fx', $remaining), 'remote_id' => 'removed-remotely',
            'source_lang' => 'en', 'target_lang' => 'de',
        ]);
        $changeGlossary = static function () use ($table, $delete): DataHandler {
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            if ($delete) {
                $handler->start([], [$table => [11 => ['delete' => 1]]]);
                $handler->process_cmdmap();
            } else {
                $handler->start([$table => [11 => ['hidden' => 1]]], []);
                $handler->process_datamap();
            }
            return $handler;
        };
        $rejectPreparation = true;
        $handler = $changeGlossary();
        self::assertNotEmpty($handler->errorLog);
        self::assertNotNull($repository->find(11));
        self::assertSame('remote-2', $store->getId('example:fx', $service->effectiveTerminology(3, 1, 'EN', 'DE')));
        self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());

        $rejectPreparation = false;
        $hookName = $delete ? 'processCmdmapClass' : 'processDatamapClass';
        $hooks = &$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php'][$hookName];
        $originalHooks = $hooks;
        $hooks[] = GlossaryWriteLockProbe::class;
        $probe = new GlossaryWriteLockProbe();
        GeneralUtility::setSingletonInstance(GlossaryWriteLockProbe::class, $probe);
        try {
            $handler = $changeGlossary();
        } finally {
            $hooks = $originalHooks;
        }
        self::assertSame([11], $probe->lockedGlossaries);
        self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
        self::assertEmpty($handler->errorLog);
        self::assertNull($repository->find(11));
        $remaining = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertSame([['source' => 'Account', 'target' => 'Konto']], $remaining->entries);
        self::assertSame('remote-3', $store->getId('example:fx', $remaining));
    }

    public function testPageAssignmentPreparesNewEffectiveDictionaryBeforeSaving(): void
    {
        $created = 0;
        $quotaReached = true;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$created, &$quotaReached): Response {
            self::assertStringEndsWith('/v3/glossaries', $uri);
            if ($method === 'GET') {
                return new Response(200, [], '{"glossaries":[]}');
            }
            if ($quotaReached && $created === 1) {
                return new Response(456);
            }
            $dictionary = $options['json']['dictionaries'][0];
            return new Response(201, [], json_encode([
                'glossary_id' => 'remote-' . ++$created,
                'name' => $options['json']['name'],
                'dictionaries' => [[
                    'source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => count(explode("\n", $dictionary['entries'])),
                ]],
            ], JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store);
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
            'uid' => 13, 'pid' => 20, 'title' => 'Additional terms', 'is_global' => 1,
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 20, 'source_term' => 'Portal', 'target_term' => 'Portal',
        ]);
        $service->publish(12);
        $service->publish(13);

        $hooks = &$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass'];
        $originalHooks = $hooks;
        $hooks[] = GlossaryWriteLockProbe::class;
        $probe = new GlossaryWriteLockProbe();
        GeneralUtility::setSingletonInstance(GlossaryWriteLockProbe::class, $probe);
        try {
            foreach ([true, false] as $quotaReached) {
                $handler = GeneralUtility::makeInstance(DataHandler::class);
                $handler->start(['pages' => [3 => [TerminologyRepository::PAGE_RELATION => 'tx_autotranslate_glossary_13']]], []);
                $handler->process_datamap();
                $terms = $service->effectiveTerminology(3, 1, 'EN', 'DE');
                self::assertSame($quotaReached, $handler->errorLog !== []);
                self::assertCount($quotaReached ? 1 : 2, $terms->entries);
                self::assertSame($quotaReached ? 'remote-1' : 'remote-2', $store->getId('example:fx', $terms));
                self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
            }
        } finally {
            $hooks = $originalHooks;
        }
        self::assertSame([3], $probe->lockedAssignments);
    }

    public function testPublicationDoesNotContactDeepLForDisabledSites(): void
    {
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::never())->method('request');
        $service = $this->setUpGlossaries(null, new DeepLTerminologyStore($this->getConnectionPool(), $requests), 'off');
        self::assertSame(['scopes' => 0, 'combinations' => 0, 'entries' => 1], $service->publish(12));
    }

    public function testPublicationLeavesDraftUnpublishedIfItWouldAddASixthGlossary(): void
    {
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::once())->method('request')->willReturnCallback(static function (string $uri, string $method): Response {
            self::assertSame('GET', $method);
            return new Response(200, [], '{"glossaries":[]}');
        });
        $pool = $this->getConnectionPool();
        $service = $this->setUpGlossaries(null, new DeepLTerminologyStore($pool, $requests), 'autotranslate', [
            1 => 'one,two,three,four,five',
        ]);
        try {
            $service->publish(12);
            self::fail('Expected publication to fail before updating the snapshot.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('This translation would use 6', $error->getMessage());
        }
        self::assertEmpty((new TerminologyRepository($pool))->find(12)['published_terms']);
    }

    public function testDeepLSynchronizationReusesExistingGlossaryAndProtectsOtherScopes(): void
    {
        $remote = [
            'glossary_id' => 'existing', 'name' => 'Existing glossary',
            'dictionaries' => [
                ['source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1],
                ['source_lang' => 'de', 'target_lang' => 'en', 'entry_count' => 3],
            ],
        ];
        $entry = "Service\tDienst";
        $writes = 0;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(
            static function (string $uri, string $method, array $options) use ($remote, &$entry, &$writes): Response {
                if ($method === 'POST') {
                    return new Response(456, [], '{"message":"Too many glossaries"}');
                }
                if ($method === 'PUT') {
                    self::assertStringEndsWith('/existing/dictionaries', $uri);
                    self::assertSame([
                        'source_lang' => 'en', 'target_lang' => 'de', 'entries_format' => 'tsv',
                        'entries' => "Service\tSupport",
                    ], $options['json']);
                    ++$writes;
                    $entry = $options['json']['entries'];
                    return new Response(200, [], '{"source_lang":"EN","target_lang":"DE","entry_count":1}');
                }
                self::assertSame('GET', $method);
                if (str_contains($uri, '/entries?')) {
                    self::assertStringEndsWith('source_lang=en&target_lang=de', $uri);
                    return new Response(200, [], json_encode(['dictionaries' => [[
                        'source_lang' => 'EN', 'target_lang' => 'DE', 'entries_format' => 'tsv', 'entries' => $entry,
                    ]]], JSON_THROW_ON_ERROR));
                }
                return new Response(200, [], json_encode(['glossaries' => [$remote]], JSON_THROW_ON_ERROR));
            }
        );
        $store = new DeepLTerminologyStore($this->getConnectionPool(), $requests);
        $service = $this->setUpGlossaries(null, $store);
        $key = 'example:fx';
        try {
            $service->publish(12);
            self::fail('Expected publication to fail at the glossary limit.');
        } catch (\RuntimeException $exception) {
            self::assertSame(456, $exception->getCode());
            self::assertStringContainsString('Glossaries visible to this API key: 1', $exception->getMessage());
            self::assertStringContainsString('Too many glossaries', $exception->getMessage());
        }
        $combination = array_key_first($service->deepLCombinations(12, $key));
        $preview = $service->compareDeepL(12, $key, $combination, $remote);
        self::assertFalse($preview['matches']);
        self::assertSame([['source' => 'Service', 'local' => 'Support', 'remote' => 'Dienst']], $preview['differences']);
        $selection = ['apiKey' => $key, 'remoteId' => 'existing', 'combination' => $combination, 'fingerprint' => $preview['fingerprint']];
        $entry = "Service\tHilfe";
        try {
            $service->publish(12, false, $selection);
            self::fail('Expected a stale comparison to fail.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('changed since the comparison', $exception->getMessage());
        }
        self::assertSame(0, $writes);
        $entry = "Service\tDienst";
        $service->publish(12, false, $selection);
        self::assertSame(1, $writes);
        self::assertTrue($service->compareDeepL(12, $key, $combination, $remote)['matches']);
        self::assertSame('existing', $store->getId($key, new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Support']])));

        $root = array_key_first($service->deepLCombinations(11, $key));
        $preview = $service->compareDeepL(11, $key, $root, $remote);
        self::assertStringContainsString('Another AutoTranslate page context', $preview['blocked']);
        self::assertSame(1, $writes);
    }

    public function testSynchronizationOffersOnlyMatchingPairsAndCanAddFrenchToTheExistingGlossary(): void
    {
        $remote = [
            'glossary_id' => 'existing', 'name' => 'Existing glossary',
            'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1]],
        ];
        $writes = 0;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(
            static function (string $uri, string $method, array $options) use (&$remote, &$writes): Response {
                if ($method === 'PUT') {
                    self::assertStringEndsWith('/existing/dictionaries', $uri);
                    self::assertSame([
                        'source_lang' => 'en', 'target_lang' => 'fr',
                        'entries_format' => 'tsv', 'entries' => "Service\tassistance",
                    ], $options['json']);
                    ++$writes;
                    $dictionary = ['source_lang' => 'en', 'target_lang' => 'fr', 'entry_count' => 1];
                    $remote['dictionaries'][] = $dictionary;
                    return new Response(200, [], json_encode($dictionary, JSON_THROW_ON_ERROR));
                }
                self::assertSame('GET', $method);
                self::assertStringEndsWith('/v3/glossaries', $uri);
                return new Response(200, [], json_encode(['glossaries' => [$remote]], JSON_THROW_ON_ERROR));
            }
        );
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store);
        $glossaries = $pool->getConnectionForTable(TerminologyRepository::GLOSSARY);
        (new TerminologyRepository($pool))->publish(11, [[
            'source_language' => 'en', 'target_language' => 'de', 'source_term' => 'Service', 'target_term' => 'Dienstleistung',
        ]]);
        $glossaries->update(TerminologyRepository::GLOSSARY, ['source_language' => 'de', 'target_language' => 'fr'], ['uid' => 12]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
            TerminologyRepository::ENTRY, ['target_term' => 'assistance'], ['glossary' => 12]
        );
        $key = 'example:fx';
        self::assertSame([], $service->deepLCombinations(12, $key));
        self::assertSame(['scopes' => 0, 'combinations' => 0, 'entries' => 1], $service->publish(12, true));

        $glossaries->update(TerminologyRepository::GLOSSARY, ['source_language' => 'en'], ['uid' => 12]);
        $combinations = $service->deepLCombinations(12, $key);
        self::assertSame(['fr'], array_column($combinations, 'target'));
        $combination = array_key_first($combinations);
        $preview = $service->compareDeepL(12, $key, $combination, $remote);
        self::assertFalse($preview['exists']);
        self::assertSame([['source' => 'Service', 'local' => 'assistance', 'remote' => '']], $preview['differences']);
        $service->publish(12, false, [
            'apiKey' => $key, 'remoteId' => 'existing', 'combination' => $combination, 'fingerprint' => $preview['fingerprint'],
        ]);
        self::assertSame(1, $writes);
        self::assertSame(['de', 'fr'], array_column($remote['dictionaries'], 'target_lang'));
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId(3);
        self::assertSame(['assistance'], array_column($service->effectiveTerms($site, 3, 2, 'EN', 'FR'), 'target'));
    }

    public function testNestedSiteRootUsesItsOwnConfigurationEvenWithGlossariesOff(): void
    {
        $this->setUpGlossaries(new RecordingTerminologyProvider());
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable('pages')->update('pages', ['autotranslate_languages' => '1'], ['uid' => 5]);
        $writer = GeneralUtility::makeInstance(class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class);
        $writer->write('nested', [
            'rootPageId' => 5, 'base' => 'https://nested.example.test/', 'autotranslatePagesEnabled' => true,
            'autotranslatePagesTextfields' => 'title', 'autotranslateGlossaryMode' => 'off',
            'languages' => [
                ['title' => 'English', 'enabled' => true, 'languageId' => 0, 'base' => '/', 'locale' => 'en_US.UTF-8'],
                ['title' => 'German', 'enabled' => true, 'languageId' => 1, 'base' => '/de/', 'locale' => 'de_DE.UTF-8', 'deeplTargetLang' => 'DE'],
            ],
        ]);
        $handler = GeneralUtility::makeInstance(\TYPO3\CMS\Core\DataHandling\DataHandler::class);
        $handler->start(['pages' => [5 => ['title' => 'Changed nested root']]], []);
        $handler->process_datamap();
        self::assertSame('Changed nested root', Records::getRecordTranslation('pages', 5, 1)['title'] ?? null);
    }

    public function testReplacementCanResumeWithCorrectedDraftAfterRejection(): void
    {
        $this->checkReplacementRecovery(false);
    }

    public function testReplacementCanRestoreOriginalDictionariesAfterRejection(): void
    {
        $this->checkReplacementRecovery(true);
    }

    public function testReplacementProtectsSiteConfigurationSelections(): void
    {
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (string $uri, string $method): Response {
            self::assertSame('GET', $method, 'A selected glossary must not be deleted or replaced');
            self::assertStringEndsWith('/old/entries?source_lang=en&target_lang=de', $uri);
            return new Response(200, [], json_encode(['dictionaries' => [[
                'source_lang' => 'en', 'target_lang' => 'de', 'entries_format' => 'tsv', 'entries' => "Service\tOriginal",
            ]]], JSON_THROW_ON_ERROR));
        });
        $store = new DeepLTerminologyStore($this->getConnectionPool(), $requests);
        $this->setUpGlossaries(null, $store);
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        $nested = $sites->getSiteByIdentifier('nested')->getConfiguration();
        $nested['languages'][1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = ['old'];
        $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($writer)->write('nested', $nested);
        $glossary = [
            'glossary_id' => 'old', 'name' => 'WebVision glossary',
            'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1]],
        ];
        $terms = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Support']]);
        $comparison = $store->compare('example:fx', $glossary, $terms);
        try {
            $store->replaceWebVisionGlossary('example:fx', 12, $glossary, $terms, $comparison);
            self::fail('Replacement must be blocked before deleting a glossary assigned to another site.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Site Configuration for nested [1]', $error->getMessage());
        }
        self::assertNull($store->pendingReplacement('example:fx', 12));
        $configuration = $sites->getAllSites(false)['nested']->getConfiguration();
        self::assertSame(['old'], $configuration['languages'][1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);
    }

    private function checkReplacementRecovery(bool $restore): void
    {
        $key = 'example:fx';
        $id = 'old';
        $name = 'WebVision glossary';
        $original = $entries = ['en:de' => "Service\tOriginal", 'de:fr' => "Anmeldung\tConnexion"];
        $writes = [];
        $incompleteBackup = true;
        $posted = [];
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$id, &$name, &$entries, &$writes, &$posted, &$incompleteBackup, $restore): Response {
            if ($method === 'DELETE') {
                self::assertSame('old', $id);
                $writes[] = $method;
                $id = '';
                return new Response(204);
            }
            if ($method === 'POST') {
                self::assertSame('', $id);
                $writes[] = $method;
                $posted[] = array_column($options['json']['dictionaries'], 'entries');
                if (count($posted) === 1) {
                    return new Response(400, [], '{"message":"Invalid entries"}');
                }
                $id = 'recovered';
                $name = $options['json']['name'];
                $entries = [];
                foreach ($options['json']['dictionaries'] as $dictionary) {
                    $entries[$dictionary['source_lang'] . ':' . $dictionary['target_lang']] = $dictionary['entries'];
                }
                if ($restore) {
                    // DeepL created the restored glossary before the response failed.
                    return new Response(503, [], '{"message":"Outcome unknown"}');
                }
            } elseif (str_ends_with($uri, '/glossaries/old') && $id !== 'old') {
                return new Response(404);
            }
            $dictionaries = [];
            foreach ($entries as $pair => $tsv) {
                [$source, $target] = explode(':', $pair);
                $dictionaries[$pair] = ['source_lang' => $source, 'target_lang' => $target, 'entry_count' => 1];
            }
            $glossary = ['glossary_id' => $id, 'name' => $name, 'dictionaries' => array_values($dictionaries)];
            if (str_contains($uri, '/entries?')) {
                parse_str(parse_url($uri, PHP_URL_QUERY), $query);
                $pair = $query['source_lang'] . ':' . $query['target_lang'];
                $body = ['dictionaries' => [$dictionaries[$pair] + ['entries_format' => 'tsv', 'entries' => $incompleteBackup && $pair === 'de:fr' ? '' : $entries[$pair]]]];
            } else {
                $body = $method === 'POST' ? $glossary : ['glossaries' => $id === '' ? [] : [$glossary]];
            }
            return new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store);
        $remote = $store->inventory($key)['old'];
        $old = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Original']]);
        $draft = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Support']]);
        $store->synchronize($key, $remote, $old, $store->compare($key, $remote, $old));
        try {
            $store->replaceWebVisionGlossary($key, 12, $remote, $draft, $store->compare($key, $remote, $draft));
            self::fail('Expected an incomplete backup to stop replacement before deletion.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('complete backup', $error->getMessage());
        }
        self::assertSame([], $writes);
        self::assertNull($store->pendingReplacement($key, 12));
        $incompleteBackup = false;
        try {
            $store->replaceWebVisionGlossary($key, 12, $remote, $draft, $store->compare($key, $remote, $draft));
            self::fail('Expected DeepL to reject the replacement.');
        } catch (\RuntimeException $error) {
            self::assertSame(400, $error->getCode());
        }
        self::assertSame(array_values($original), array_column($store->pendingReplacement($key, 12)['original'], 'entries'));
        self::assertSame(['DELETE', 'POST'], $writes);
        $repository = new TerminologyRepository($pool);
        if ($restore) {
            try {
                $service->restoreDeepLGlossary(12, $key);
                self::fail('Expected the response to restoration to fail.');
            } catch (\RuntimeException $error) {
                self::assertSame(503, $error->getCode());
            }
            $service->restoreDeepLGlossary(12, $key);
            self::assertSame($original, $entries);
            self::assertSame('recovered', $store->boundId($key, $old));
            self::assertEmpty($repository->find(12)['published_terms']);
        } else {
            $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
                TerminologyRepository::ENTRY, ['target_term' => 'Corrected'], ['glossary' => 12]
            );
            $service->publish(12, false, ['apiKey' => $key, 'resumeReplacement' => true]);
            self::assertSame(['en:de' => "Service\tCorrected", 'de:fr' => $original['de:fr']], $entries);
            self::assertSame('', $store->boundId($key, $old));
            self::assertStringContainsString('Corrected', $repository->find(12)['published_terms']);
        }
        self::assertSame(['DELETE', 'POST', 'POST'], $writes);
        self::assertNull($store->pendingReplacement($key, 12));
    }

    public function testSynchronizingAfterLostPutResponseRemovesOnlyStaleBindingsForThePair(): void
    {
        $remote = [
            'glossary_id' => 'existing', 'name' => 'Glossary',
            'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de'], ['source_lang' => 'de', 'target_lang' => 'fr']],
        ];
        $entries = "Service\tOriginal";
        $writes = 0;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$entries, &$writes): Response {
            if ($method === 'PUT') {
                ++$writes;
                $entries = $options['json']['entries'];
                return new Response(503, [], '{"message":"Outcome unknown"}');
            }
            return new Response(200, [], json_encode(['dictionaries' => [[
                'source_lang' => 'en', 'target_lang' => 'de', 'entries_format' => 'tsv', 'entries' => $entries,
            ]]], JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $key = 'example:fx';
        $old = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Original']]);
        $draft = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Corrected']]);
        $french = new Terminology('DE', 'FR', [['source' => 'Anmeldung', 'target' => 'Connexion']]);
        $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
            'fingerprint' => $store->fingerprint($key, $french), 'remote_id' => 'existing', 'source_lang' => 'de', 'target_lang' => 'fr',
        ]);
        $store->synchronize($key, $remote, $old, $store->compare($key, $remote, $old));
        try {
            $store->synchronize($key, $remote, $draft, $store->compare($key, $remote, $draft));
            self::fail('Expected the update response to fail.');
        } catch (\RuntimeException $error) {
            self::assertSame(503, $error->getCode());
        }
        $comparison = $store->compare($key, $remote, $draft);
        self::assertTrue($comparison['matches']);
        // A second key on the same account has already linked this exact revision.
        $secondKey = 'second-key:fx';
        $store->synchronize($secondKey, $remote, $draft, $comparison);
        $legacyKey = 'legacy-key:fx';
        $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
            'fingerprint' => $store->fingerprint($legacyKey, $draft), 'remote_id' => 'existing', 'source_lang' => 'en', 'target_lang' => 'de',
        ]);
        $store->synchronize($key, $remote, $draft, $comparison);
        self::assertSame('', $store->boundId($key, $old));
        self::assertSame('existing', $store->boundId($key, $draft));
        self::assertSame('existing', $store->boundId($key, $french));
        self::assertSame('existing', $store->boundId($secondKey, $draft));
        self::assertSame('existing', $store->boundId($legacyKey, $draft));
        self::assertSame(1, $writes);
    }


    public function testSynchronizingChangedEntriesKeepsCompatibleLegacyBindings(): void
    {
        $resource = ['glossary_id' => 'shared', 'name' => 'Shared', 'dictionaries' => [[
            'source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1,
        ]]];
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (string $uri, string $method): Response {
            return $method === 'PUT'
                ? new Response(200, [], '{"source_lang":"en","target_lang":"de","entry_count":1}')
                : new Response(200, [], '{"dictionaries":[{"source_lang":"en","target_lang":"de","entries_format":"tsv","entries":"Service\tRemote change"}]}');
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $terms = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Support']]);
        $legacy = $pool->getConnectionForTable('tx_autotranslate_glossary_resource');
        foreach (['second:fx', 'third:fx'] as $key) {
            $legacy->insert('tx_autotranslate_glossary_resource', [
                'fingerprint' => $store->fingerprint($key, $terms), 'remote_id' => 'shared',
                'source_lang' => 'en', 'target_lang' => 'de',
            ]);
        }
        $old = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Remote change']]);
        $legacy->insert('tx_autotranslate_glossary_resource', [
            'fingerprint' => $store->fingerprint('first:fx', $old), 'remote_id' => 'shared',
            'source_lang' => 'en', 'target_lang' => 'de',
        ]);
        $comparison = $store->compare('first:fx', $resource, $terms);
        self::assertFalse($comparison['matches']);
        self::assertSame('', $store->synchronizationBlock('shared', $terms, [['second:fx', $terms]], $comparison));
        $store->rememberLegacyBindings('shared', [['first:fx', $old], ['second:fx', $terms]]);
        $store->synchronize('first:fx', $resource, $terms, $comparison);
        self::assertSame('', $store->boundId('first:fx', $old));
        self::assertSame('shared', $store->boundId('first:fx', $terms));
        self::assertSame('shared', $store->boundId('second:fx', $terms));
        self::assertSame('shared', $store->boundId('third:fx', $terms));
    }

    public function testBulkMoveChecksTheTermsRemainingAfterEachCommand(): void
    {
        $remote = [];
        $rejectCombined = true;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$remote, &$rejectCombined): Response {
            if ($method === 'POST') {
                $id = 'remote-' . (count($remote) + 1);
                $dictionary = $options['json']['dictionaries'][0];
                $count = count(explode("\n", $dictionary['entries']));
                if ($rejectCombined && $count > 1) {
                    return new Response(456);
                }
                $remote[$id] = [
                    'name' => $options['json']['name'],
                    'glossary_id' => $id,
                    'dictionaries' => [$dictionary + ['entry_count' => $count]],
                ];
                return new Response(201, [], json_encode($remote[$id], JSON_THROW_ON_ERROR));
            }
            if (str_ends_with($uri, '/glossaries')) {
                return new Response(200, [], json_encode(['glossaries' => array_values($remote)], JSON_THROW_ON_ERROR));
            }
            preg_match('~/glossaries/([^/?]+)~', $uri, $match);
            return new Response(200, [], json_encode($remote[$match[1]], JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store);
        $pool->getConnectionForTable('pages')->insert('pages', ['uid' => 6, 'pid' => 1, 'title' => 'Destination', 'doktype' => 254]);
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->update(TerminologyRepository::GLOSSARY, ['pid' => 2], ['uid' => 11]);
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->update(TerminologyRepository::GLOSSARY, ['pid' => 4], ['uid' => 12]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
            TerminologyRepository::ENTRY, ['source_term' => 'Account', 'target_term' => 'Konto'], ['glossary' => 12]
        );
        $service->publish(11);
        $service->publish(12);

        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], [TerminologyRepository::GLOSSARY => [11 => ['move' => 6], 12 => ['move' => 6]]]);
        $handler->process_cmdmap();
        self::assertStringContainsString('DeepL could not prepare the terminology', implode(' ', $handler->errorLog));
        $repository = new TerminologyRepository($pool);
        self::assertSame(6, (int)$repository->find(11)['pid']);
        self::assertSame(4, (int)$repository->find(12)['pid']);
        self::assertNotSame('', $store->getId('example:fx', $service->effectiveTerminology(6, 1, 'EN', 'DE')));

        $rejectCombined = false;
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], [TerminologyRepository::GLOSSARY => [12 => ['move' => 6]]]);
        $handler->process_cmdmap();
        self::assertSame([], $handler->errorLog);
        $terms = $service->effectiveTerminology(6, 1, 'EN', 'DE');
        self::assertCount(2, $terms->entries);
        self::assertSame('remote-3', $store->getId('example:fx', $terms));
    }


    public function testMovingTwoPagesPreparesFinalDictionaryAndHoldsThePublicationLock(): void
    {
        $count = 0;
        $calls = 0;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (string $uri, string $method, array $options) use (&$count, &$calls): Response {
            ++$calls;
            if ($method === 'GET') {
                return new Response(200, [], '{"glossaries":[]}');
            }
            $dictionary = $options['json']['dictionaries'][0];
            return new Response(201, [], json_encode([
                'glossary_id' => 'remote-' . ++$count, 'name' => $options['json']['name'],
                'dictionaries' => [$dictionary + ['entry_count' => count(explode("\n", $dictionary['entries']))]],
            ], JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store);
        $glossaries = $pool->getConnectionForTable(TerminologyRepository::GLOSSARY);
        $glossaries->update(TerminologyRepository::GLOSSARY, ['pid' => 4], ['uid' => 11]);
        $glossaries->update(TerminologyRepository::GLOSSARY, ['pid' => 3], ['uid' => 12]);
        $pool->getConnectionForTable('pages')->insert('pages', ['uid' => 6, 'pid' => 1, 'title' => 'Second destination', 'doktype' => 1]);
        $glossaries->insert(TerminologyRepository::GLOSSARY, [
            'uid' => 13, 'pid' => 6, 'title' => 'Third glossary', 'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 6, 'source_term' => 'Other', 'target_term' => 'Andere',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
            TerminologyRepository::ENTRY, ['source_term' => 'Account', 'target_term' => 'Konto'], ['glossary' => 12]
        );
        $service->publish(11);
        $service->publish(12);
        $service->publish(13);

        $pages = $pool->getConnectionForTable('pages');
        foreach ([1, 2, 4] as $pageId) {
            $pages->update('pages', ['perms_everybody' => 31], ['uid' => $pageId]);
        }
        $pages->update('pages', ['perms_everybody' => 3], ['uid' => 3]);
        $pool->getConnectionForTable('be_groups')->insert('be_groups', [
            'uid' => 2, 'title' => 'Page editors', 'tables_select' => 'pages',
            'tables_modify' => 'pages', 'db_mountpoints' => '1',
        ]);
        $pool->getConnectionForTable('be_users')->insert('be_users', [
            'uid' => 2, 'username' => 'page-editor', 'usergroup' => '2', 'options' => 1,
        ]);
        $this->setUpBackendUser(2);
        self::assertTrue($GLOBALS['BE_USER']->check('tables_modify', 'pages'));
        $before = $calls;
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], ['pages' => [3 => ['move' => 4]]]);
        $handler->process_cmdmap();
        self::assertNotEmpty($handler->errorLog);
        self::assertSame(2, (int)Records::getRecord('pages', 3)['pid']);
        self::assertSame($before, $calls);
        $this->setUpBackendUser(1);

        $hooks = &$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['moveRecordClass'];
        $originalHooks = $hooks;
        $hooks[] = GlossaryWriteLockProbe::class;
        $probe = new GlossaryWriteLockProbe();
        GeneralUtility::setSingletonInstance(GlossaryWriteLockProbe::class, $probe);
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], ['pages' => [3 => ['move' => 4], 4 => ['move' => 6]]]);
        try {
            $handler->process_cmdmap();
            self::assertSame([], $handler->errorLog);
            self::assertSame(4, (int)Records::getRecord('pages', 3)['pid']);
            self::assertSame(6, (int)Records::getRecord('pages', 4)['pid']);
            self::assertSame([3, 4], $probe->lockedPages);
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
            $terms = $service->effectiveTerminology(3, 1, 'EN', 'DE');
            self::assertCount(3, $terms->entries);
            self::assertNotSame('', $store->boundId('example:fx', $terms));
        } finally {
            $hooks = $originalHooks;
            TranslationHelper::clearRuntimeRootlines();
        }
    }

    public function testDeletingGlossaryStoragePreparesRemainingDictionariesForSurvivingPages(): void
    {
        $quotaReached = false;
        $created = [];
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store);
        $table = TerminologyRepository::GLOSSARY;

        $pages = $pool->getConnectionForTable('pages');
        $pages->insert('pages', ['uid' => 21, 'pid' => 20, 'title' => 'More glossaries', 'doktype' => 254]);
        $pages->update('pages', [TerminologyRepository::PAGE_RELATION => '13'], ['uid' => 3]);
        $pool->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 21, 'title' => 'Additional glossary', 'is_global' => 1,
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $entries = $pool->getConnectionForTable(TerminologyRepository::ENTRY);
        $entries->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 21, 'source_term' => 'Other', 'target_term' => 'Andere',
        ]);
        $entries->delete(TerminologyRepository::ENTRY, ['glossary' => 10, 'source_term' => 'Service']);
        $entries->update(TerminologyRepository::ENTRY, ['source_term' => 'Account', 'target_term' => 'Konto'], ['glossary' => 12]);
        foreach ([10, 13, 11, 12] as $glossaryId) {
            $service->publish($glossaryId);
        }

        $repository = new TerminologyRepository($pool);
        $initial = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertCount(4, $initial->entries);
        self::assertNotSame('', $store->boundId('example:fx', $initial));

        foreach ([true, false] as $quotaReached) {
            $created = [];
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            $handler->start([], ['pages' => [20 => ['delete' => 1]]]);
            $handler->process_cmdmap();
            self::assertSame($quotaReached, $handler->errorLog !== []);
            self::assertSame($quotaReached, $repository->find(10) !== null);
            self::assertSame($quotaReached, $repository->find(13) !== null);
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
        }

        self::assertNotEmpty($created);
        foreach ($created as $dictionary) {
            self::assertStringNotContainsString('Portal', $dictionary);
            self::assertStringNotContainsString('Other', $dictionary);
        }
        $remaining = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertCount(2, $remaining->entries);
        self::assertNotSame('', $store->boundId('example:fx', $remaining));
    }

    public function testMovingDraftGlossaryHoldsPublicationLockUntilWrite(): void
    {
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store);
        $table = TerminologyRepository::GLOSSARY;
        $glossaries = $pool->getConnectionForTable($table);
        $glossaries->update($table, ['pid' => 3], ['uid' => 11]);
        $glossaries->insert($table, [
            'uid' => 13, 'pid' => 4, 'title' => 'Destination glossary', 'source_language' => 'en', 'target_language' => 'de',
        ]);
        $entries = $pool->getConnectionForTable(TerminologyRepository::ENTRY);
        $entries->update(TerminologyRepository::ENTRY, ['pid' => 3], ['glossary' => 11]);
        $entries->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 4, 'source_term' => 'Other', 'target_term' => 'Andere',
        ]);
        $service->publish(13);

        $handler = $this->runMoveWithInterleaving($table, 11, 4, static function (): void {
            self::assertTrue(GlossaryWriteLockProbe::publicationIsLocked());
        });
        self::assertSame([], $handler->errorLog);
        self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
        $service->publish(11);

        self::assertSame(4, (int)Records::getRecord($table, 11)['pid']);
        $terms = $service->effectiveTerminology(4, 1, 'EN', 'DE');
        self::assertCount(2, $terms->entries);
        self::assertNotSame('', $store->boundId('example:fx', $terms));
    }

    public function testPageMoveRejectsDestinationMovedIntoItsOwnBranch(): void
    {
        $this->setUpGlossaries(null);
        $handler = $this->runMoveWithInterleaving('pages', 3, 4, static function (): void {
            $competingMove = GeneralUtility::makeInstance(DataHandler::class);
            $competingMove->start([], ['pages' => [4 => ['move' => 3]]]);
            $competingMove->process_cmdmap();
            self::assertSame([], $competingMove->errorLog);
        });

        self::assertNotEmpty($handler->errorLog);
        self::assertSame(3, (int)Records::getRecord('pages', 4)['pid']);
        self::assertSame(2, (int)Records::getRecord('pages', 3)['pid']);
        self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
    }

    private function runMoveWithInterleaving(string $table, int $id, int $destination, \Closure $interleave): DataHandler
    {
        $hooks = &$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['moveRecordClass'];
        $original = $hooks;
        array_unshift($hooks, GlossaryMoveInterleaving::class);
        $probe = new GlossaryMoveInterleaving($table, $id, $interleave);
        GeneralUtility::setSingletonInstance(GlossaryMoveInterleaving::class, $probe);
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        try {
            $handler->start([], [$table => [$id => ['move' => $destination]]]);
            $handler->process_cmdmap();
            self::assertTrue($probe->ran);
            return $handler;
        } finally {
            $hooks = $original;
        }
    }

    private function glossaryStoreForPlacementTest(array &$created, bool &$quotaReached, array &$deleted = [], string $blockedKey = ''): DeepLTerminologyStore
    {
        $count = 0;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$count, &$created, &$quotaReached, &$deleted, $blockedKey): Response {
            if ($method === 'GET') {
                return str_ends_with($uri, '/glossaries')
                    ? new Response(200, [], '{"glossaries":[]}')
                    : new Response(404);
            }
            if ($method === 'DELETE') {
                $deleted[] = basename($uri);
                return new Response(204);
            }
            self::assertSame('POST', $method);
            if ($quotaReached || $options['headers']['Authorization'] === 'DeepL-Auth-Key ' . $blockedKey) {
                return new Response(456);
            }
            $dictionary = $options['json']['dictionaries'][0];
            $created[] = $dictionary['entries'];
            return new Response(201, [], json_encode([
                'glossary_id' => 'remote-' . ++$count, 'name' => $options['json']['name'],
                'dictionaries' => [$dictionary + ['entry_count' => count(explode("\n", $dictionary['entries']))]],
            ], JSON_THROW_ON_ERROR));
        });
        return new DeepLTerminologyStore($this->getConnectionPool(), $requests);
    }


    public function testMovingGlossaryStorageBetweenSitesRequiresPublicationRightsAndScope(): void
    {
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store);
        $table = TerminologyRepository::GLOSSARY;
        $entryTable = TerminologyRepository::ENTRY;
        $pages = $pool->getConnectionForTable('pages');
        $pages->update('pages', ['doktype' => 254], ['uid' => 4]);
        $pages->insert('pages', ['uid' => 6, 'pid' => 4, 'title' => 'Glossaries', 'doktype' => 254, 'perms_everybody' => 31]);
        $pool->getConnectionForTable($table)->update($table, ['pid' => 6], ['uid' => 11]);
        $pool->getConnectionForTable($entryTable)->update($entryTable, ['pid' => 6], ['glossary' => 11]);
        $pages->update('pages', [TerminologyRepository::PAGE_RELATION => '11'], ['uid' => 3]);
        foreach ([1, 2, 3, 4, 5] as $pageId) {
            $pages->update('pages', ['perms_everybody' => 31], ['uid' => $pageId]);
        }
        $service->publish(11);
        $initial = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertNotNull($initial);
        self::assertCount(1, $initial->entries);

        $groups = $pool->getConnectionForTable('be_groups');
        $groups->insert('be_groups', [
            'uid' => 2, 'title' => 'Page editors', 'tables_select' => 'pages,' . $table . ',' . $entryTable,
            'tables_modify' => 'pages,' . $table . ',' . $entryTable,
            'db_mountpoints' => '1', 'allowed_languages' => '0,1',
        ]);
        $pool->getConnectionForTable('be_users')->insert('be_users', [
            'uid' => 2, 'username' => 'page-editor', 'usergroup' => '2', 'options' => 1,
        ]);

        $move = function (): DataHandler {
            $this->setUpBackendUser(2);
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            $handler->start([], ['pages' => [4 => ['move' => 5]]]);
            $handler->process_cmdmap();
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
            return $handler;
        };

        self::assertStringContainsString('requires publication rights', implode(' ', $move()->errorLog));
        self::assertSame(1, (int)Records::getRecord('pages', 4)['pid']);

        $groups->update('be_groups', ['custom_options' => 'autotranslateGlossary:publish'], ['uid' => 2]);
        $pages->update('pages', ['perms_everybody' => Permission::PAGE_SHOW | Permission::PAGE_NEW], ['uid' => 5]);
        self::assertStringContainsString('outside your publication scope', implode(' ', $move()->errorLog));
        self::assertSame(1, (int)Records::getRecord('pages', 4)['pid']);
        self::assertEquals($initial, $service->effectiveTerminology(3, 1, 'EN', 'DE'));

        $pages->update('pages', ['perms_everybody' => 31], ['uid' => 5]);
        self::assertSame([], $move()->errorLog);
        self::assertSame(5, (int)Records::getRecord('pages', 4)['pid']);
        self::assertNull($service->effectiveTerminology(3, 1, 'EN', 'DE'));
        $terms = $service->effectiveTerminology(6, 1, 'EN', 'DE');
        self::assertNotNull($terms);
        self::assertCount(1, $terms->entries);
        self::assertNotSame('', $store->boundId('example:fx', $terms));
    }

    public function testRelativePageMoveRejectsAnAnchorThatChangedParent(): void
    {
        $service = $this->setUpGlossaries(null);
        $pages = $this->getConnectionPool()->getConnectionForTable('pages');
        $pages->update('pages', ['sorting' => 256], ['uid' => 3]);
        $pages->insert('pages', ['uid' => 6, 'pid' => 2, 'title' => 'Move target', 'doktype' => 1, 'sorting' => 512]);

        $handler = $this->moveWithCompetingAnchorMove($service, 'pages', 3, 6);
        self::assertStringContainsString('The destination page changed', implode(' ', $handler->errorLog));
        self::assertSame(2, (int)Records::getRecord('pages', 3)['pid']);
        self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());

        $retry = GeneralUtility::makeInstance(DataHandler::class);
        $retry->start([], ['pages' => [3 => ['move' => -6]]]);
        $retry->process_cmdmap();
        self::assertSame([], $retry->errorLog);
        self::assertSame(4, (int)Records::getRecord('pages', 3)['pid']);
    }

    public function testRelativeGlossaryMoveUsesTheCurrentAnchorParent(): void
    {
        if ((new Typo3Version())->getMajorVersion() >= 13) {
            self::markTestSkipped('Relative moves of tables without a sorting field are unsupported in TYPO3 v13.');
        }
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store);
        $table = TerminologyRepository::GLOSSARY;
        $glossaries = $pool->getConnectionForTable($table);
        $glossaries->update($table, ['pid' => 3], ['uid' => 11]);
        $glossaries->update($table, ['pid' => 4], ['uid' => 12]);
        $glossaries->insert($table, ['uid' => 14, 'pid' => 2, 'title' => 'Draft anchor']);
        $entries = $pool->getConnectionForTable(TerminologyRepository::ENTRY);
        $entries->update(TerminologyRepository::ENTRY, ['pid' => 3], ['glossary' => 11]);
        $entries->update(TerminologyRepository::ENTRY, [
            'pid' => 4, 'source_term' => 'Other', 'target_term' => 'Andere',
        ], ['glossary' => 12]);
        $service->publish(11);
        $service->publish(12);

        $handler = $this->moveWithCompetingAnchorMove($service, $table, 11, 14);
        self::assertSame([], $handler->errorLog);
        self::assertSame(4, (int)Records::getRecord($table, 11)['pid']);
        self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
        $terms = $service->effectiveTerminology(4, 1, 'EN', 'DE');
        self::assertNotNull($terms);
        self::assertCount(2, $terms->entries);
        self::assertNotSame('', $store->boundId('example:fx', $terms));
    }

    private function moveWithCompetingAnchorMove(ManagedGlossaryService $service, string $table, int $id, int $anchor): DataHandler
    {
        $realLocks = GeneralUtility::makeInstance(LockFactory::class);
        $locks = $this->createMock(LockFactory::class);
        $anchorMoved = false;
        $locks->method('createLocker')->willReturnCallback(static function (
            string $key, int $capabilities = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE
        ) use ($table, $anchor, $realLocks, &$anchorMoved): LockingStrategyInterface {
            if (!$anchorMoved && $key === 'autotranslate-terminology-publish') {
                $anchorMoved = true;
                $competitor = GeneralUtility::makeInstance(DataHandler::class);
                $competitor->start([], [$table => [$anchor => ['move' => 4]]]);
                $competitor->process_cmdmap();
                self::assertSame([], $competitor->errorLog);
            }
            return $realLocks->createLocker($key, $capabilities);
        });
        $factory = new \ReflectionProperty(ManagedGlossaryService::class, 'lockFactory');
        if (PHP_VERSION_ID < 80100) {
            $factory->setAccessible(true);
        }
        $previousFactory = $factory->getValue($service);
        $factory->setValue($service, $locks);
        try {
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            $handler->start([], [$table => [$id => ['move' => -$anchor]]]);
            $handler->process_cmdmap();
            self::assertTrue($anchorMoved);
            self::assertSame(4, (int)Records::getRecord($table, $anchor)['pid']);
            return $handler;
        } finally {
            $factory->setValue($service, $previousFactory);
        }
    }

    public function testCreatingNestedSitePreparesRemainingGlossariesOnParentSite(): void
    {
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store);
        $table = TerminologyRepository::GLOSSARY;
        $glossaries = $pool->getConnectionForTable($table);
        $glossaries->update($table, ['pid' => 3], ['uid' => 12]);
        $glossaries->insert($table, [
            'uid' => 13, 'pid' => 4, 'title' => 'Only in old site', 'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable('pages')->update('pages', [TerminologyRepository::PAGE_RELATION => '13'], ['uid' => 3]);
        $entries = $pool->getConnectionForTable(TerminologyRepository::ENTRY);
        $entries->update(TerminologyRepository::ENTRY, [
            'pid' => 3, 'source_term' => 'Account', 'target_term' => 'Konto',
        ], ['glossary' => 12]);
        $entries->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 4, 'source_term' => 'Other', 'target_term' => 'Andere',
        ]);
        foreach ([13, 11, 12] as $glossaryId) {
            $service->publish($glossaryId);
        }

        $oldTerms = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertNotNull($oldTerms);
        self::assertCount(3, $oldTerms->entries);
        self::assertNotSame('', $store->boundId('example:fx', $oldTerms));

        $legacy = (new Typo3Version())->getMajorVersion() < 12;
        $router = GeneralUtility::makeInstance(Router::class);
        $route = $router->match($router->getRouteCollection()->get($legacy ? 'site_configuration' : 'site_configuration.save')->getPath());
        $request = (new ServerRequest('https://example.test/typo3' . $route->getPath(), 'POST'))
            ->withQueryParams(['action' => 'save'])
            ->withAttribute('route', $route)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withParsedBody([
                'doSave' => 1, '_savedok' => 1, 'rootPageId' => 4,
                'data' => [
                    'site' => ['NEWsite' => [
                        'identifier' => 'created-site', 'base' => 'https://created.example.test/',
                        'autotranslateGlossaryMode' => 'off', 'languages' => 'NEWlanguage',
                    ]],
                    'site_language' => ['NEWlanguage' => [
                        'languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => 1,
                    ]],
                ],
            ]);
        $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $handler = $this->siteConfigurationHandler();
        $finder = new \ReflectionProperty(ManagedGlossaryService::class, 'siteFinder');
        if (PHP_VERSION_ID < 80100) {
            $finder->setAccessible(true);
        }
        $sites = $finder->getValue($service);
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $request;
        try {
            $middleware = new SiteGlossarySelection();
            $quotaReached = true;
            $middleware->process($request, $handler);
            self::assertArrayNotHasKey('created-site', $sites->getAllSites(false));
            self::assertEquals($oldTerms, $service->effectiveTerminology(3, 1, 'EN', 'DE'));
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());

            $quotaReached = false;
            $middleware->process($request, $handler);
            self::assertSame('off', $sites->getAllSites(false)['created-site']->getConfiguration()['autotranslateGlossaryMode']);
            self::assertSame(4, $sites->getSiteByPageId(4)->getRootPageId());
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
            $remaining = $service->effectiveTerminology(3, 1, 'EN', 'DE');
            self::assertNotNull($remaining);
            self::assertCount(2, $remaining->entries);
            self::assertNotSame('', $store->boundId('example:fx', $remaining));
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testDeletingNestedSitePreparesParentGlossariesBeforeRemovingTheSite(): void
    {
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store);
        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 5, 'title' => 'Nested glossary',
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 5, 'source_term' => 'Other', 'target_term' => 'Andere',
        ]);
        $pool->getConnectionForTable('pages')->update('pages', [TerminologyRepository::PAGE_RELATION => '13'], ['uid' => 3]);
        $service->publish(13);
        $service->publish(11);
        $original = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertNotNull($original);
        self::assertCount(1, $original->entries);
        self::assertNotSame('', $store->boundId('example:fx', $original));

        $request = $this->siteConfigurationRequest('delete', 'nested', ['site' => 'nested']);
        $handler = $this->siteConfigurationHandler();
        $middleware = new SiteGlossarySelection();
        $finder = new \ReflectionProperty(ManagedGlossaryService::class, 'siteFinder');
        if (PHP_VERSION_ID < 80100) {
            $finder->setAccessible(true);
        }
        $sites = $finder->getValue($service);
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $request;
        try {
            $quotaReached = true;
            $middleware->process($request, $handler);
            self::assertArrayHasKey('nested', $sites->getAllSites(false));
            self::assertEquals($original, $service->effectiveTerminology(3, 1, 'EN', 'DE'));
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());

            $quotaReached = false;
            $middleware->process($request, $handler);
            $sites = $finder->getValue($service);
            self::assertArrayNotHasKey('nested', $sites->getAllSites(false));
            self::assertSame(1, $sites->getSiteByPageId(5)->getRootPageId());
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());

            foreach ([3, 5] as $pageId) {
                $terms = $service->effectiveTerminology($pageId, 1, 'EN', 'DE');
                self::assertNotNull($terms);
                self::assertCount(2, $terms->entries);
                self::assertNotSame('', $store->boundId('example:fx', $terms));
            }
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testConcurrentSiteSavesValidateTheLanguagesActuallyWritten(): void
    {
        $pool = $this->getConnectionPool();
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (string $uri, string $method): Response {
            self::assertStringEndsWith('/v3/glossaries', $uri);
            self::assertSame('GET', $method);
            return new Response(200, [], json_encode(['glossaries' => [[
                'glossary_id' => 'regional', 'name' => 'Regional', 'dictionaries' => [
                    ['source_lang' => 'en', 'target_lang' => 'de'],
                    ['source_lang' => 'en', 'target_lang' => 'fr'],
                    ['source_lang' => 'nl', 'target_lang' => 'de'],
                ],
            ]]], JSON_THROW_ON_ERROR));
        });
        $service = $this->setUpGlossaries(null, new DeepLTerminologyStore($pool, $requests), 'autotranslate', [1 => 'regional']);
        $this->withValidDeepLStatus(function () use ($service): void {
            TranslationCacheService::getLanguageList('deepl_source_languages_' . md5('example:fx'), static fn (): array => [['English', 'EN'], ['Dutch', 'NL']]);
            TranslationCacheService::getLanguageList('deepl_target_languages_' . md5('example:fx'), static fn (): array => [['German', 'DE'], ['French', 'FR']]);
            $sites = GeneralUtility::makeInstance(SiteFinder::class);
            $rows = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
            $body = [
                'doSave' => 1, '_savedok' => 1,
                OriginalSiteIdentifier::FIELD => 'main',
                OriginalSiteIdentifier::REVISION_FIELD => $this->siteRevision('main'),
                'data' => ['site' => [1 => ['identifier' => 'main', 'languages' => '0,1,2']]],
            ];
            $changeSource = $body;
            $changeSource['data']['site_language'] = [0 => ['deeplSourceLang' => 'NL'] + $rows[0]];
            $changeTarget = $body;
            $changeTarget['data']['site_language'] = [1 => ['deeplTargetLang' => 'FR'] + $rows[1]];
            $request = $this->siteConfigurationRequest('save', 'main', $changeSource);
            $competingRequest = $request->withParsedBody($changeTarget);

            $this->processConcurrentSiteRequests($service, $request, $competingRequest);
            $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
            self::assertSame('FR', $saved[1]['deeplTargetLang']);
            self::assertSame('regional', $saved[1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);
            self::assertSame('EN', $saved[0]['deeplSourceLang']);
            $messages = GeneralUtility::makeInstance(FlashMessageService::class)
                ->getMessageQueueByIdentifier()->getAllMessagesAndFlush();
            self::assertCount(1, $messages);
            self::assertStringContainsString('site configuration changed while this form was open', $messages[0]->getMessage());
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
        });
    }

    private function processConcurrentSiteRequests(
        ManagedGlossaryService $service, ServerRequestInterface $request, ServerRequestInterface $competingRequest
    ): void {
        $middleware = new SiteGlossarySelection();
        $handler = $this->siteConfigurationHandler();
        $realLocks = GeneralUtility::makeInstance(LockFactory::class);
        $lockFactory = $this->createMock(LockFactory::class);
        $competingRequestRan = false;
        $lockFactory->method('createLocker')->willReturnCallback(static function (
            string $key, int $capabilities = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE
        ) use ($competingRequest, $handler, $middleware, $realLocks, &$competingRequestRan): LockingStrategyInterface {
            if (!$competingRequestRan && $key === 'autotranslate-terminology-publish') {
                $competingRequestRan = true;
                $previousRequest = $GLOBALS['TYPO3_REQUEST'];
                $GLOBALS['TYPO3_REQUEST'] = $competingRequest;
                try {
                    $middleware->process($competingRequest, $handler);
                } finally {
                    $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
                }
            }
            return $realLocks->createLocker($key, $capabilities);
        });
        $factory = new \ReflectionProperty(ManagedGlossaryService::class, 'lockFactory');
        if (PHP_VERSION_ID < 80100) {
            $factory->setAccessible(true);
        }
        $previousFactory = $factory->getValue($service);
        $factory->setValue($service, $lockFactory);
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $request;
        try {
            $middleware->process($request, $handler);
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
            $factory->setValue($service, $previousFactory);
        }
        self::assertTrue($competingRequestRan);
    }

    private function siteConfigurationRequest(string $action, string $identifier, array $body): ServerRequestInterface
    {
        if ($action === 'save' && $identifier !== '') {
            $body += [
                OriginalSiteIdentifier::FIELD => $identifier,
                OriginalSiteIdentifier::REVISION_FIELD => $this->siteRevision($identifier),
            ];
        }
        $legacy = (new Typo3Version())->getMajorVersion() < 12;
        $router = GeneralUtility::makeInstance(Router::class);
        $name = $legacy || $action === 'overview' ? 'site_configuration' : 'site_configuration.' . $action;
        $route = clone $router->match($router->getRouteCollection()->get($name)->getPath());
        $route->setOption('target', static function (ServerRequestInterface $request) use ($legacy, $action): ResponseInterface {
            self::assertTrue(GlossaryWriteLockProbe::publicationIsLocked());
            $controller = GeneralUtility::makeInstance(SiteConfigurationController::class);
            if ($legacy) {
                return $controller->handleRequest($request);
            }
            if ($action === 'overview') {
                return $controller->overviewAction($request);
            }
            return $action === 'save' ? $controller->saveAction($request) : $controller->deleteAction($request);
        });
        $method = $action === 'overview' || ($legacy && $action === 'delete') ? 'GET' : 'POST';
        $query = ['site' => $identifier, 'action' => $action];
        if ($action === 'delete') {
            $revision = $this->siteRevision($identifier);
            if ($legacy) {
                $query[OriginalSiteIdentifier::REVISION_FIELD] = $revision;
            } else {
                $body['site'] = $identifier . ':' . $revision;
            }
        }
        $request = (new ServerRequest('https://example.test/typo3' . $route->getPath(), $method))
            ->withQueryParams($query)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', $route);
        if ($method === 'POST') {
            $request = $request->withParsedBody($body);
        }
        return $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
    }

    private function siteRevision(string $identifier): string
    {
        return SiteConfigurationRevisionData::revision(
            $identifier,
            GeneralUtility::makeInstance(SiteConfiguration::class)->load($identifier)
        );
    }

    private function siteConfigurationHandler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ManagedGlossaryTest::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
                $target = $request->getAttribute('route')->getOption('target');
                return $target($request);
            }
        };
    }

    public function testRejectedSiteRequestDoesNotPrepareDeepLGlossaries(): void
    {
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::never())->method('request');
        $store = new DeepLTerminologyStore($this->getConnectionPool(), $requests);
        $service = $this->setUpGlossaries(null, $store, 'off');
        $service->publish(12);

        $request = $this->siteConfigurationRequest('save', 'main', [
            'doSave' => 1,
            'data' => ['site' => [1 => [
                'identifier' => 'main', 'languages' => '0,1,2', 'autotranslateGlossaryMode' => 'autotranslate',
            ]]],
        ]);
        $handler = GeneralUtility::makeInstance(\TYPO3\CMS\Backend\Http\RequestHandler::class);
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        try {
            $response = (new SiteGlossarySelection())->process($request, $handler);
            self::assertSame(302, $response->getStatusCode());
            self::assertStringContainsString('login', $response->getHeaderLine('Location'));
            $sites = GeneralUtility::makeInstance(SiteFinder::class)->getAllSites(false);
            self::assertSame('off', $sites['main']->getConfiguration()['autotranslateGlossaryMode']);
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testSiteSaveReloadsRootMappingAfterAnotherRequestDeletesASite(): void
    {
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store, 'off');
        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 5, 'title' => 'Nested glossary',
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 5, 'source_term' => 'Other', 'target_term' => 'Andere',
        ]);
        $service->publish(13);

        $delete = $this->siteConfigurationRequest('delete', 'nested', ['site' => 'nested']);
        $save = $this->siteConfigurationRequest('save', 'main', [
            'doSave' => 1,
            'data' => ['site' => [1 => [
                'identifier' => 'main', 'languages' => '0,1,2', 'autotranslateGlossaryMode' => 'autotranslate',
            ]]],
        ]);
        $this->processConcurrentSiteRequests($service, $save, $delete);
        $sites = GeneralUtility::makeInstance(SiteFinder::class)->getAllSites(false);
        self::assertArrayNotHasKey('nested', $sites);
        self::assertSame('autotranslate', $sites['main']->getConfiguration()['autotranslateGlossaryMode']);
        $terms = $service->effectiveTerminology(5, 1, 'EN', 'DE');
        self::assertNotNull($terms);
        self::assertNotSame('', $store->boundId('example:fx', $terms));
    }

    public function testSavingAnEditDoesNotRecreateAConcurrentlyDeletedSite(): void
    {
        $service = $this->setUpGlossaries(new RecordingTerminologyProvider(), null, 'off');
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        self::assertSame('nested', $sites->getSiteByPageId(5)->getIdentifier());
        $delete = $this->siteConfigurationRequest('delete', 'nested', ['site' => 'nested']);
        $edit = $this->siteConfigurationRequest('save', 'nested', [
            'doSave' => 1,
            'rootPageId' => 5,
            'data' => [
                'site' => [5 => [
                    'identifier' => 'nested', 'base' => 'https://nested.example.test/', 'languages' => '0',
                    'autotranslateGlossaryMode' => 'off',
                ]],
                'site_language' => [0 => [
                    'languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => 1,
                    'deeplSourceLang' => 'EN',
                ]],
            ],
        ]);
        $edit = $edit->withQueryParams(['action' => 'save']);
        $this->processConcurrentSiteRequests($service, $edit, $delete);
        self::assertArrayNotHasKey('nested', $sites->getAllSites(false));
        $messages = GeneralUtility::makeInstance(FlashMessageService::class)
            ->getMessageQueueByIdentifier()->getAllMessagesAndFlush();
        self::assertCount(1, $messages);
        self::assertStringContainsString('This site configuration no longer exists.', $messages[0]->getMessage());
        self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
    }

    public function testConcurrentCreationDoesNotDuplicateSiteRoot(): void
    {
        $service = $this->setUpGlossaries(new RecordingTerminologyProvider(), null, 'off');
        $this->getConnectionPool()->getConnectionForTable('pages')->update('pages', ['is_siteroot' => 1], ['uid' => 4]);

        $first = $this->siteConfigurationRequest('save', '', [
            'doSave' => 1, 'rootPageId' => 4,
            'data' => [
                'site' => ['NEWfirst' => [
                    'identifier' => 'created-first', 'base' => 'https://created-first.example.test/',
                    'autotranslateGlossaryMode' => 'autotranslate', 'languages' => 'NEWlanguage',
                ]],
                'site_language' => ['NEWlanguage' => [
                    'languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => 1,
                ]],
            ],
        ]);
        $secondBody = $first->getParsedBody();
        $row = $secondBody['data']['site']['NEWfirst'];
        $secondBody['data']['site'] = ['NEWsecond' => [
            'identifier' => 'created-second', 'base' => 'https://created-second.example.test/',
            'autotranslateGlossaryMode' => 'off',
        ] + $row];
        $second = $first->withParsedBody($secondBody);

        $this->processConcurrentSiteRequests($service, $second, $first);
        $siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
        $sites = $siteFinder->getAllSites(false);
        self::assertSame(4, $sites['created-first']->getRootPageId());
        self::assertSame('created-first', $siteFinder->getSiteByPageId(4)->getIdentifier());
        self::assertArrayNotHasKey('created-second', $sites);
        $messages = GeneralUtility::makeInstance(FlashMessageService::class)
            ->getMessageQueueByIdentifier()->getAllMessagesAndFlush();
        self::assertCount(1, $messages);
        self::assertStringContainsString('already exists for this root page', $messages[0]->getMessage());
    }

    public function testAddingAnUnpublishedGlobalGlossarySkipsProviderPreparation(): void
    {
        $provider = new RecordingTerminologyProvider();
        $provider->requiresPreparedTerminology = true;
        $service = $this->setUpGlossaries($provider);
        $table = TerminologyRepository::GLOSSARY;
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 20, 'title' => 'Global draft', 'is_global' => 1,
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 20, 'source_term' => 'Draft', 'target_term' => 'Entwurf',
        ]);
        $service->publish(10);
        $before = $service->effectiveTerminology(1, 1, 'EN', 'DE');
        self::assertNotNull($before);
        $provider->failPreparation = true;

        $request = $this->siteConfigurationRequest('save', 'main', [
            'doSave' => 1,
            'data' => ['site' => [1 => [
                'identifier' => 'main', 'languages' => '0,1,2', 'autotranslateGlobalGlossaries' => '10,13',
            ]]],
        ])->withQueryParams(['action' => 'save']);
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $request;
        try {
            (new SiteGlossarySelection())->process($request, $this->siteConfigurationHandler());
            $sites = GeneralUtility::makeInstance(SiteFinder::class)->getAllSites(false);
            $messages = GeneralUtility::makeInstance(FlashMessageService::class)
                ->getMessageQueueByIdentifier()->getAllMessagesAndFlush();
            self::assertSame('10,13', $sites['main']->getConfiguration()['autotranslateGlobalGlossaries'], implode(' ', array_map(
                static fn ($message): string => $message->getMessage(), $messages
            )));
            $after = $service->effectiveTerminology(1, 1, 'EN', 'DE');
            self::assertNotNull($after);
            self::assertSame($before->fingerprint(), $after->fingerprint());
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testSiteSaveCanRemoveAConflictingGlobalGlossary(): void
    {
        $service = $this->setUpGlossaries(new RecordingTerminologyProvider());
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
            'uid' => 13, 'pid' => 20, 'title' => 'Conflicting glossary', 'is_global' => 1,
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 20, 'source_term' => 'Portal', 'target_term' => 'Startseite',
        ]);
        $service->publish(10);
        $service->publish(13);

        // A deployment links two previously published glossaries in config.yaml.
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        $configuration = $sites->getAllSites(false)['main']->getConfiguration();
        $configuration['autotranslateGlobalGlossaries'] = '10,13';
        $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($writer)->write('main', $configuration);
        self::assertSame('10,13', $sites->getAllSites(false)['main']->getConfiguration()['autotranslateGlobalGlossaries']);

        $request = $this->siteConfigurationRequest('save', 'main', [
            'doSave' => 1,
            'data' => ['site' => [1 => [
                'identifier' => 'main', 'languages' => '0,1,2', 'autotranslateGlobalGlossaries' => '10',
            ]]],
        ])->withQueryParams(['action' => 'save']);
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $request;
        try {
            (new SiteGlossarySelection())->process($request, $this->siteConfigurationHandler());
            $messages = GeneralUtility::makeInstance(FlashMessageService::class)
                ->getMessageQueueByIdentifier()->getAllMessagesAndFlush();
            self::assertSame('10', $sites->getAllSites(false)['main']->getConfiguration()['autotranslateGlobalGlossaries'], implode(' ', array_map(
                static fn ($message): string => $message->getMessage(), $messages
            )));
            $terms = $service->effectiveTerminology(1, 1, 'EN', 'DE');
            self::assertNotNull($terms);
            self::assertSame('Portal', array_column($terms->entries, 'target', 'source')['Portal']);
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testStaleEditCannotOverwriteSiteRecreatedAtTheSameRoot(): void
    {
        $this->setUpGlossaries(new RecordingTerminologyProvider(), null, 'off');

        $edit = $this->siteConfigurationRequest('save', 'nested', [
            'doSave' => 1, 'rootPageId' => 5,
            'data' => ['site' => [5 => [
                'identifier' => 'nested', 'base' => 'https://stale.example.test/', 'languages' => '0',
                'autotranslateGlossaryMode' => 'off',
            ]]],
        ])->withQueryParams(['action' => 'save']);

        $delete = $this->siteConfigurationRequest('delete', 'nested', ['site' => 'nested']);
        $create = $this->siteConfigurationRequest('save', '', [
            'doSave' => 1, 'rootPageId' => 5,
            'data' => [
                'site' => ['NEWreplacement' => [
                    'identifier' => 'replacement', 'base' => 'https://replacement.example.test/',
                    'autotranslateGlossaryMode' => 'autotranslate', 'languages' => 'NEWlanguage',
                ]],
                'site_language' => ['NEWlanguage' => [
                    'languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => 1,
                ]],
            ],
        ])->withQueryParams(['action' => 'save']);

        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $middleware = new SiteGlossarySelection();
        $handler = $this->siteConfigurationHandler();
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        try {
            $GLOBALS['TYPO3_REQUEST'] = $delete;
            $middleware->process($delete, $handler);
            self::assertArrayNotHasKey('nested', $sites->getAllSites(false));
            $GLOBALS['TYPO3_REQUEST'] = $create;
            $middleware->process($create, $handler);
            self::assertSame(5, $sites->getAllSites(false)['replacement']->getRootPageId());
            $GLOBALS['TYPO3_REQUEST'] = $edit;
            $middleware->process($edit, $handler);
            $persisted = $sites->getAllSites(false);
            self::assertArrayHasKey('replacement', $persisted);
            self::assertArrayNotHasKey('nested', $persisted);
            self::assertSame('autotranslate', $persisted['replacement']->getConfiguration()['autotranslateGlossaryMode']);
            $messages = GeneralUtility::makeInstance(FlashMessageService::class)
                ->getMessageQueueByIdentifier()->getAllMessagesAndFlush();
            self::assertCount(1, $messages);
            self::assertStringContainsString('This form no longer matches', $messages[0]->getMessage());

            $renameBody = $edit->getParsedBody();
            $renameBody[OriginalSiteIdentifier::FIELD] = 'replacement';
            $renameBody[OriginalSiteIdentifier::REVISION_FIELD] = $this->siteRevision('replacement');
            $renameBody['data']['site'][5]['identifier'] = 'renamed';
            $rename = $edit->withParsedBody($renameBody);
            $GLOBALS['TYPO3_REQUEST'] = $rename;
            $middleware->process($rename, $handler);
            $persisted = $sites->getAllSites(false);
            self::assertSame(5, $persisted['renamed']->getRootPageId());
            self::assertArrayNotHasKey('replacement', $persisted);
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testStaleEditCannotOverwriteSiteRecreatedWithTheSameIdentifier(): void
    {
        $this->setUpGlossaries(new RecordingTerminologyProvider(), null, 'off');

        $edit = $this->siteConfigurationRequest('save', 'nested', [
            'doSave' => 1, 'rootPageId' => 5,
            'data' => ['site' => [5 => [
                'identifier' => 'nested', 'base' => 'https://stale.example.test/', 'languages' => '0',
                'autotranslateGlossaryMode' => 'off',
            ]]],
        ])->withQueryParams(['action' => 'save']);

        $delete = $this->siteConfigurationRequest('delete', 'nested', ['site' => 'nested']);
        $create = $this->siteConfigurationRequest('save', '', [
            'doSave' => 1, 'rootPageId' => 5,
            'data' => [
                'site' => ['NEWreplacement' => [
                    'identifier' => 'nested', 'base' => 'https://replacement.example.test/',
                    'autotranslateGlossaryMode' => 'autotranslate', 'languages' => 'NEWlanguage',
                ]],
                'site_language' => ['NEWlanguage' => [
                    'languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => 1,
                ]],
            ],
        ])->withQueryParams(['action' => 'save']);

        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $middleware = new SiteGlossarySelection();
        $handler = $this->siteConfigurationHandler();
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        try {
            $GLOBALS['TYPO3_REQUEST'] = $delete;
            $middleware->process($delete, $handler);
            self::assertArrayNotHasKey('nested', $sites->getAllSites(false));
            $GLOBALS['TYPO3_REQUEST'] = $create;
            $middleware->process($create, $handler);
            self::assertSame(5, $sites->getAllSites(false)['nested']->getRootPageId());
            $GLOBALS['TYPO3_REQUEST'] = $edit;
            $middleware->process($edit, $handler);
            $persisted = $sites->getAllSites(false);
            self::assertSame('https://replacement.example.test/', (string)$persisted['nested']->getBase());
            self::assertSame('autotranslate', $persisted['nested']->getConfiguration()['autotranslateGlossaryMode']);
            $messages = GeneralUtility::makeInstance(FlashMessageService::class)
                ->getMessageQueueByIdentifier()->getAllMessagesAndFlush();
            self::assertCount(1, $messages);
            self::assertStringContainsString('site configuration changed while this form was open', $messages[0]->getMessage());
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testStaleDeletionPreservesSiteRecreatedWithSameIdentifier(): void
    {
        $this->setUpGlossaries(new RecordingTerminologyProvider(), null, 'off');

        $original = GeneralUtility::makeInstance(SiteConfiguration::class)->load('nested');
        $overview = $this->siteConfigurationRequest('overview', '', []);
        $delete = $this->siteConfigurationRequest('delete', 'nested', ['site' => 'nested']);
        $create = $this->siteConfigurationRequest('save', '', [
            'doSave' => 1, 'rootPageId' => 5,
            'data' => [
                'site' => ['NEWreplacement' => [
                    'identifier' => 'nested', 'base' => 'https://replacement.example.test/',
                    'autotranslateGlossaryMode' => 'autotranslate', 'languages' => 'NEWlanguage',
                ]],
                'site_language' => ['NEWlanguage' => [
                    'languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => 1,
                ]],
            ],
        ])->withQueryParams(['action' => 'save']);

        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $middleware = new SiteGlossarySelection();
        $handler = $this->siteConfigurationHandler();
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        try {
            $GLOBALS['TYPO3_REQUEST'] = $overview;
            $response = $middleware->process($overview, $handler);
            $html = (string)$response->getBody();
            $revision = $this->siteRevision('nested');
            if ($delete->getMethod() === 'GET') {
                self::assertStringContainsString('site=nested&amp;' . OriginalSiteIdentifier::REVISION_FIELD . '=' . $revision, $html);
            } else {
                self::assertStringContainsString('value="nested:' . $revision . '"', $html);
            }

            $GLOBALS['TYPO3_REQUEST'] = $delete;
            $middleware->process($delete, $handler);
            self::assertArrayNotHasKey('nested', $sites->getAllSites(false));
            $GLOBALS['TYPO3_REQUEST'] = $create;
            $middleware->process($create, $handler);
            self::assertSame(5, $sites->getAllSites(false)['nested']->getRootPageId());
            $GLOBALS['TYPO3_REQUEST'] = $delete;
            $middleware->process($delete, $handler);
            $persisted = $sites->getAllSites(false);
            self::assertArrayHasKey('nested', $persisted);
            self::assertSame('https://replacement.example.test/', (string)$persisted['nested']->getBase());

            $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
            GeneralUtility::makeInstance($writer)->write('nested', $original);
            $middleware->process($delete, $handler);
            self::assertArrayHasKey('nested', $sites->getAllSites(false));

            $currentDelete = $this->siteConfigurationRequest('delete', 'nested', ['site' => 'nested']);
            $GLOBALS['TYPO3_REQUEST'] = $currentDelete;
            $middleware->process($currentDelete, $handler);
            self::assertArrayNotHasKey('nested', $sites->getAllSites(false));
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testSiteActivationDoesNotRebindAnotherSitesFullGlossarySelection(): void
    {
        $resource = ['glossary_id' => 'regional', 'name' => 'Former regional glossary', 'dictionaries' => [[
            'source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1,
        ]]];
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (string $uri, string $method) use ($resource): Response {
            self::assertSame('GET', $method);
            self::assertStringContainsString('/v3/glossaries/regional', $uri);
            return str_contains($uri, '/entries?')
                ? new Response(200, [], '{"dictionaries":[{"source_lang":"en","target_lang":"de","entries_format":"tsv","entries":"Service\tSupport"}]}')
                : new Response(200, [], json_encode($resource, JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $selected = 'old,one,two,three,four';
        $service = $this->setUpGlossaries(null, $store, 'autotranslate', [1 => $selected]);
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        $nested = $sites->getAllSites(false)['nested']->getConfiguration();
        $nested['autotranslateGlossaryMode'] = 'off';
        $nested['languages'][1]['deeplTargetLang'] = 'DE-CH';
        unset($nested['languages'][1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);
        $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($writer)->write('nested', $nested);
        $sites->getAllSites(false);

        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
            'uid' => 13, 'pid' => 5, 'title' => 'Nested terms', 'source_language' => 'en', 'target_language' => 'de',
        ]);
        $repository = new TerminologyRepository($pool);
        foreach ([12, 13] as $id) {
            $repository->publish($id, [[
                'source_language' => 'en', 'target_language' => 'de', 'source_term' => 'Service', 'target_term' => 'Support',
            ]]);
        }
        $key = 'example:fx';
        $mainTerms = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertNotNull($mainTerms);
        $regionalTerms = new Terminology('EN', 'DE-CH', $mainTerms->entries);
        $bindings = $pool->getConnectionForTable('tx_autotranslate_glossary_resource');
        foreach ([['old', 'de', $mainTerms], ['regional', 'de-ch', $regionalTerms]] as [$id, $target, $terms]) {
            $bindings->insert('tx_autotranslate_glossary_resource', [
                'fingerprint' => $store->contextFingerprint($key, $terms), 'remote_id' => $id,
                'source_lang' => 'en', 'target_lang' => $target,
            ]);
        }
        self::assertSame(5, count(DeepLTerminologyStore::translationIds(explode(',', $selected), $store->getId($key, $mainTerms))));

        $save = $this->siteConfigurationRequest('save', 'nested', [
            'doSave' => 1,
            'data' => ['site' => [5 => [
                'identifier' => 'nested', 'languages' => '0,1,2', 'autotranslateGlossaryMode' => 'autotranslate',
            ]]],
        ])->withQueryParams(['action' => 'save']);
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $save;
        try {
            (new SiteGlossarySelection())->process($save, $this->siteConfigurationHandler());
            self::assertSame('old', $store->getId($key, $mainTerms));
            self::assertSame('off', $sites->getAllSites(false)['nested']->getConfiguration()['autotranslateGlossaryMode']);
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testChangingSiteKeyPreparesGlossariesInSitesThatInheritIt(): void
    {
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store);
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        $nested = $sites->getAllSites(false)['nested']->getConfiguration();
        unset($nested['deeplAuthKey']);
        $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($writer)->write('nested', $nested);
        $sites->getAllSites(false);

        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 5, 'title' => 'Nested glossary',
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 5, 'source_term' => 'Other', 'target_term' => 'Andere',
        ]);
        $service->publish(13);
        $terms = $service->effectiveTerminology(5, 1, 'EN', 'DE');
        self::assertNotNull($terms);
        self::assertSame('example:fx', TranslationHelper::apiKey(5)['key']);
        self::assertNotSame('', $store->boundId('example:fx', $terms));

        $save = $this->siteConfigurationRequest('save', 'main', [
            'doSave' => 1,
            'data' => ['site' => [1 => [
                'identifier' => 'main', 'languages' => '0,1,2', 'deeplAuthKey' => 'replacement:fx',
            ]]],
        ]);
        $handler = $this->siteConfigurationHandler();
        $middleware = new SiteGlossarySelection();
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $save;
        try {
            $quotaReached = true;
            $middleware->process($save, $handler);
            $sites->getAllSites(false);
            self::assertSame('example:fx', TranslationHelper::apiKey(5)['key']);

            $quotaReached = false;
            $middleware->process($save, $handler);
            $sites->getAllSites(false);
            self::assertSame('replacement:fx', TranslationHelper::apiKey(5)['key']);
            self::assertNotSame('', $store->boundId('replacement:fx', $terms));
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testCreatingSiteWithOccupiedIdentifierKeepsExistingFallbackKey(): void
    {
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store);
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        $nested = $sites->getAllSites(false)['nested']->getConfiguration();
        unset($nested['deeplAuthKey']);
        $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($writer)->write('nested', $nested);
        $sites->getAllSites(false);

        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 5, 'title' => 'Nested glossary',
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 5, 'source_term' => 'Other', 'target_term' => 'Andere',
        ]);
        $service->publish(13);
        self::assertSame('example:fx', TranslationHelper::apiKey(5)['key']);

        $save = $this->siteConfigurationRequest('save', 'main', [
            'doSave' => 1, 'rootPageId' => 4,
            'data' => [
                'site' => ['NEWsite' => [
                    'identifier' => ' Main ', 'base' => 'https://created.example.test/',
                    'autotranslateGlossaryMode' => 'off', 'deeplAuthKey' => 'third:fx', 'languages' => 'NEWlanguage',
                ]],
                'site_language' => ['NEWlanguage' => [
                    'languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => 1,
                ]],
            ],
        ]);

        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $save;
        try {
            // The new site's account cannot create glossaries. Neither creation nor the existing site's
            // translation requires this, since Core retains "main" and generates "main-..." for the new site.
            $quotaReached = true;
            (new SiteGlossarySelection())->process($save, $this->siteConfigurationHandler());
            $mapping = array_map(static fn ($site): int => $site->getRootPageId(), $sites->getAllSites(false));
            self::assertContains(4, $mapping);
            self::assertSame(1, $mapping['main']);
            self::assertStringStartsWith('main-', (string)array_search(4, $mapping, true));
            self::assertSame('example:fx', TranslationHelper::apiKey(5)['key']);
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testRestoredPagePreparesCurrentPublishedGlossaries(): void
    {
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached);
        $service = $this->setUpGlossaries(null, $store);
        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 4, 'title' => 'Referenced glossary',
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $entries = $pool->getConnectionForTable(TerminologyRepository::ENTRY);
        $entries->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 4, 'source_term' => 'Export', 'target_term' => 'Exportierung',
        ]);
        $entries->update(TerminologyRepository::ENTRY, ['source_term' => 'Desk'], ['glossary' => 12]);
        $pool->getConnectionForTable('pages')->update('pages', [TerminologyRepository::PAGE_RELATION => '13'], ['uid' => 3]);
        foreach ([11, 12, 13] as $glossaryId) {
            $service->publish($glossaryId);
        }
        $old = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertNotNull($old);
        self::assertCount(3, $old->entries);
        self::assertNotSame('', $store->boundId('example:fx', $old));

        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], ['pages' => [3 => ['delete' => 1]]]);
        $handler->process_cmdmap();
        self::assertSame(1, (int)BackendUtility::getRecord('pages', 3, '*', '', false)['deleted']);
        $entries->update(TerminologyRepository::ENTRY, ['target_term' => 'Angebot'], ['glossary' => 11]);
        $service->publish(11);

        $quotaReached = true;
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], ['pages' => [3 => ['undelete' => 1]]]);
        $handler->process_cmdmap();
        self::assertNotEmpty($handler->errorLog);
        self::assertSame(1, (int)BackendUtility::getRecord('pages', 3, '*', '', false)['deleted']);
        self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());

        $quotaReached = false;
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], ['pages' => [3 => ['undelete' => 1]]]);
        $handler->process_cmdmap();
        self::assertSame([], $handler->errorLog);
        self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());
        self::assertSame(0, (int)BackendUtility::getRecord('pages', 3, '*', '', false)['deleted']);
        TranslationHelper::clearRuntimeRootlines();
        $restored = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertNotNull($restored);
        self::assertCount(3, $restored->entries);
        self::assertSame('Angebot', array_column($restored->entries, 'target', 'source')['Service']);
        self::assertNotSame('', $store->boundId('example:fx', $restored));
    }

    public function testPublicationReloadsSiteMappingsAfterConcurrentSiteDeletion(): void
    {
        $provider = new RecordingTerminologyProvider();
        $service = $this->setUpGlossaries($provider);
        $table = TerminologyRepository::GLOSSARY;
        $this->getConnectionPool()->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 5, 'title' => 'Scope in nested branch',
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $finder = GeneralUtility::makeInstance(SiteFinder::class);
        self::assertSame('nested', $finder->getSiteByPageId(5)->getIdentifier());
        $realLocks = GeneralUtility::makeInstance(LockFactory::class);
        $locks = $this->createMock(LockFactory::class);
        $deleted = false;
        $locks->method('createLocker')->willReturnCallback(static function (
            string $key, int $capabilities = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE
        ) use ($realLocks, &$deleted): LockingStrategyInterface {
            if (!$deleted && $key === 'autotranslate-terminology-publish') {
                $deleted = true;
                $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
                GeneralUtility::makeInstance($writer)->delete('nested');
            }
            return $realLocks->createLocker($key, $capabilities);
        });
        $factory = new \ReflectionProperty(ManagedGlossaryService::class, 'lockFactory');
        if (PHP_VERSION_ID < 80100) {
            $factory->setAccessible(true);
        }
        $factory->setValue($service, $locks);
        self::assertGreaterThan(0, $service->publish(11)['scopes']);
        self::assertTrue($deleted);
    }

    public function testPageMoveReloadsSiteMappingsAfterConcurrentSiteDeletion(): void
    {
        $service = $this->setUpGlossaries(null);
        $table = TerminologyRepository::GLOSSARY;
        $this->getConnectionPool()->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 5, 'title' => 'Scope in nested branch',
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $finder = GeneralUtility::makeInstance(SiteFinder::class);
        self::assertSame('nested', $finder->getSiteByPageId(5)->getIdentifier());
        $realLocks = GeneralUtility::makeInstance(LockFactory::class);
        $locks = $this->createMock(LockFactory::class);
        $deleted = false;
        $locks->method('createLocker')->willReturnCallback(static function (
            string $key, int $capabilities = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE
        ) use ($realLocks, &$deleted): LockingStrategyInterface {
            if (!$deleted && $key === 'autotranslate-terminology-publish') {
                $deleted = true;
                $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
                GeneralUtility::makeInstance($writer)->delete('nested');
            }
            return $realLocks->createLocker($key, $capabilities);
        });
        $factory = new \ReflectionProperty(ManagedGlossaryService::class, 'lockFactory');
        if (PHP_VERSION_ID < 80100) {
            $factory->setAccessible(true);
        }
        $factory->setValue($service, $locks);
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], ['pages' => [3 => ['move' => 4]]]);
        $handler->process_cmdmap();
        self::assertTrue($deleted);
        self::assertSame([], $handler->errorLog);
        self::assertSame(4, (int)BackendUtility::getRecord('pages', 3)['pid']);
    }

    public function testSiteActivationPreparesPublishedTermsForCustomProvider(): void
    {
        $provider = new RecordingTerminologyProvider();
        $provider->requiresPreparedTerminology = true;
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::never())->method('request');
        $store = new DeepLTerminologyStore($this->getConnectionPool(), $requests);
        $service = $this->setUpGlossaries($provider, $store, 'off', [1 => 'a,b,c,d,e,f'], [], [], '');
        $service->publish(12);
        self::assertSame([], $provider->prepared);

        $request = $this->siteConfigurationRequest('save', 'main', [
            'doSave' => 1,
            'data' => ['site' => [1 => [
                'identifier' => 'main', 'languages' => '0,1,2', 'autotranslateGlossaryMode' => 'autotranslate',
            ]]],
        ]);
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $request;
        try {
            $middleware = new SiteGlossarySelection();
            $handler = $this->siteConfigurationHandler();
            $sites = GeneralUtility::makeInstance(SiteFinder::class);
            $provider->failPreparation = true;
            $middleware->process($request, $handler);
            self::assertSame('off', $sites->getAllSites(false)['main']->getConfiguration()['autotranslateGlossaryMode']);
            self::assertFalse(GlossaryWriteLockProbe::publicationIsLocked());

            $provider->failPreparation = false;
            $middleware->process($request, $handler);
            self::assertSame('autotranslate', $sites->getAllSites(false)['main']->getConfiguration()['autotranslateGlossaryMode']);
            $effective = $service->effectiveTerminology(3, 1, 'EN', 'DE');
            self::assertNotNull($effective);
            $scoped = $service->scopeProvider($provider, 3, 1, 'EN', 'DE');
            self::assertSame('Support', $scoped->translate(['Service'], 'EN', 'DE')[0]->text);
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testPageMovePreparesNewGlossaryCombinationForCustomProvider(): void
    {
        $provider = new RecordingTerminologyProvider();
        $provider->requiresPreparedTerminology = true;
        $service = $this->setUpGlossaries($provider);
        $pool = $this->getConnectionPool();
        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 4, 'title' => 'Destination glossary',
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 4, 'source_term' => 'Export', 'target_term' => 'Exportieren',
        ]);
        $pool->getConnectionForTable('pages')->update('pages', [TerminologyRepository::PAGE_RELATION => '12'], ['uid' => 3]);
        $service->publish(12);
        $service->publish(13);

        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], ['pages' => [3 => ['move' => 4]]]);
        $handler->process_cmdmap();
        self::assertSame([], $handler->errorLog);
        self::assertSame(4, (int)BackendUtility::getRecord('pages', 3)['pid']);
        $scoped = $service->scopeProvider($provider, 3, 1, 'EN', 'DE');
        self::assertSame(['Support', 'Exportieren'], array_column($scoped->translate(['Service', 'Export'], 'EN', 'DE'), 'text'));
    }

    public function testMovingBetweenEquivalentGlossariesSkipsProviderPreparation(): void
    {
        $provider = new RecordingTerminologyProvider();
        $provider->requiresPreparedTerminology = true;
        $service = $this->setUpGlossaries($provider);
        $pool = $this->getConnectionPool();
        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->insert($table, [
            'uid' => 13, 'pid' => 4, 'title' => 'Same vocabulary',
            'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 4, 'source_term' => 'Service', 'target_term' => 'Support',
        ]);
        $service->publish(12);
        $service->publish(13);

        $before = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        $destination = $service->effectiveTerminology(4, 1, 'EN', 'DE');
        self::assertNotNull($before);
        self::assertNotNull($destination);
        self::assertSame($before->fingerprint(), $destination->fingerprint());
        $provider->failPreparation = true;

        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], ['pages' => [3 => ['move' => 4]]]);
        $handler->process_cmdmap();
        self::assertSame([], $handler->errorLog);
        self::assertSame(4, (int)BackendUtility::getRecord('pages', 3)['pid']);
        $after = $service->effectiveTerminology(3, 1, 'EN', 'DE');
        self::assertNotNull($after);
        self::assertSame($before->fingerprint(), $after->fingerprint());
    }

    public function testUnsuccessfulSiteActivationRemovesNewGlossaryAndAllowsRetry(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(false, false);
    }

    public function testUnsuccessfulSiteActivationPreservesExistingGlossary(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(true, false);
    }

    public function testUnsuccessfulSiteActivationCleansUpAfterCoreRejectsTheSave(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(false, true);
    }

    public function testUnsuccessfulSiteActivationPreservesExistingGlossaryWhenOnlyTheRenamePersists(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(true, true, true);
    }

    public function testUnsuccessfulSiteActivationPreservesExistingGlossaryWhenDeepLTimesOut(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(true, false, false, true);
    }

    public function testUnsuccessfulSiteActivationReconcilesADeepLGlossaryThatAppearsAfterRollback(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(true, false, false, true, true);
    }

    public function testUnsuccessfulSiteActivationRetainsBindingsNeededAfterTheRename(): void
    {
        $this->assertPartialRenamePreparesActuallyInheritedKey(false);
    }

    public function testUnsuccessfulSiteActivationPreparesTheKeyInheritedAfterPartialRename(): void
    {
        $this->assertPartialRenamePreparesActuallyInheritedKey(true);
    }

    public function testUnsuccessfulSiteActivationRetriesTimedOutRollbackDeletion(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(true, false, false, false, false, true);
    }

    public function testUnsuccessfulSiteActivationRevertsRenameIfInheritedGlossaryCannotBePrepared(): void
    {
        $this->assertPartialRenamePreparesActuallyInheritedKey(true, true);
    }

    public function testUnsuccessfulSiteActivationRecoversDespiteAnUnrelatedGlossaryConflict(): void
    {
        $this->assertPartialRenamePreparesActuallyInheritedKey(true, false, true);
    }

    public function testUnsuccessfulSiteActivationReconcilesPendingCleanupBeforePublishing(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(true, false, false, false, false, true, true);
    }

    public function testUnsuccessfulSiteActivationPreservesDeepLGlossaryAdoptedBeforeRetry(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(true, false, false, false, false, true, true, true);
    }

    public function testUnsuccessfulSiteActivationRecreatesMissingGlossaryAfterPartialRename(): void
    {
        $this->assertPartialRenamePreparesActuallyInheritedKey(true, false, false, true);
    }

    public function testUnsuccessfulSiteActivationDoesNotBlockPublishingWithAnExistingGlossary(): void
    {
        $this->assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(true, false, false, false, false, true, true, false, true);
    }

    private function assertPartialRenamePreparesActuallyInheritedKey(bool $submitAnotherKey, bool $rejectInheritedKey = false, bool $unrelatedConflict = false, bool $staleBinding = false): void
    {
        $created = [];
        $quotaReached = false;
        $pool = $this->getConnectionPool();
        $deleted = [];
        $store = $this->glossaryStoreForPlacementTest($created, $quotaReached, $deleted, $rejectInheritedKey ? 'replacement:fx' : '');
        $service = $this->setUpGlossaries(null, $store);
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        $configured = $sites->getAllSites(false);
        $nested = $configured['nested']->getConfiguration();
        $nested['deeplAuthKey'] = 'replacement:fx';
        $inheriting = array_replace($nested, ['rootPageId' => 4, 'base' => 'https://inheriting.example.test/']);
        unset($inheriting['deeplAuthKey']);
        $writerClass = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        $writer = GeneralUtility::makeInstance($writerClass);
        $writer->write('nested', $nested);
        $writer->write('zz-inheriting', $inheriting);
        $sites->getAllSites(false);

        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
            'uid' => 13, 'pid' => 4, 'title' => 'Inherited profile', 'source_language' => 'en', 'target_language' => 'de',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
            'glossary' => 13, 'pid' => 4, 'source_term' => 'Service', 'target_term' => 'Support',
        ]);
        $service->publish(13);
        if ($unrelatedConflict) {
            $pool->getConnectionForTable('pages')->insert('pages', ['uid' => 6, 'pid' => 0, 'title' => 'Independent', 'is_siteroot' => 1]);
            $writer->write('zz-independent', array_replace($nested, [
                'rootPageId' => 6, 'base' => 'https://independent.example.test/',
                'deeplAuthKey' => 'independent:fx', 'autotranslateGlobalGlossaries' => '10,14',
            ]));
            $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
                'uid' => 14, 'pid' => 20, 'title' => 'Conflicting global', 'is_global' => 1, 'source_language' => 'en', 'target_language' => 'de',
            ]);
            $repository = new TerminologyRepository($pool);
            foreach ([10 => 'Portal', 14 => 'Startseite'] as $id => $target) {
                $repository->publish($id, [[
                    'source_language' => 'en', 'target_language' => 'de', 'source_term' => 'Portal', 'target_term' => $target,
                ]]);
            }
        }
        $terms = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Support']]);
        self::assertSame('example:fx', TranslationHelper::apiKey(4)['key']);
        $original = $store->getId('example:fx', $terms);
        if ($staleBinding) {
            // The placement mock answers GET for a glossary ID with 404.
            $table = 'tx_autotranslate_glossary_resource';
            $pool->getConnectionForTable($table)->insert($table, [
                'fingerprint' => $store->contextFingerprint('replacement:fx', $terms),
                'remote_id' => 'deleted-at-deepl', 'source_lang' => 'en', 'target_lang' => 'de',
            ]);
        }

        $oldIdentifier = $submitAnotherKey ? 'nested' : 'main';
        $newIdentifier = $submitAnotherKey ? 'aaa-nested' : 'zz-main';
        $root = $submitAnotherKey ? 5 : 1;
        $fields = ['identifier' => $newIdentifier, 'languages' => '0,1,2'];
        if ($submitAnotherKey) {
            $fields['deeplAuthKey'] = 'submitted:fx';
        }
        $save = $this->siteConfigurationRequest('save', $oldIdentifier, [
            'doSave' => 1,
            'data' => ['site' => [$root => $fields]],
        ]);
        $route = clone $save->getAttribute('route');
        $route->setOption('target', static function () use ($writer, $oldIdentifier, $newIdentifier): ResponseInterface {
            $writer->rename($oldIdentifier, $newIdentifier);
            return new Response(303);
        });
        $save = $save->withAttribute('route', $route);
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $save;
        try {
            (new SiteGlossarySelection())->process($save, $this->siteConfigurationHandler());
            $persisted = $sites->getAllSites(false);
            if ($rejectInheritedKey) {
                self::assertArrayHasKey($oldIdentifier, $persisted);
                self::assertArrayNotHasKey($newIdentifier, $persisted);
                self::assertSame('example:fx', TranslationHelper::apiKey(4)['key']);
                self::assertSame('', $store->boundId('replacement:fx', $terms));
            } else {
                self::assertArrayHasKey($newIdentifier, $persisted);
                self::assertSame('replacement:fx', TranslationHelper::apiKey(4)['key']);
                self::assertNotSame($original, $store->getId('replacement:fx', $terms));
                if ($staleBinding) {
                    self::assertSame('remote-3', $store->getId('replacement:fx', $terms));
                }
            }
            self::assertSame($original, $store->getId('example:fx', $terms));
            self::assertSame('', $store->boundId('submitted:fx', $terms));
            self::assertSame($submitAnotherKey ? ['remote-2'] : [], $deleted);
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    private function assertUnsuccessfulSiteActivationRollsBackDeepLPreparation(
        bool $existingBinding, bool $coreRejectsSave, bool $rename = false, bool $timeout = false, bool $lateVisibility = false, bool $cleanupTimeout = false, bool $publishInstead = false, bool $adoptPending = false, bool $reuseWithBrokenDelete = false
    ): void {
        $hideNextInventory = false;
        $failFirstDelete = $cleanupTimeout;
        $inventory = [];
        $deleted = [];
        $timedOut = $timeout;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$inventory, &$deleted, $rename, &$timeout, $lateVisibility, &$hideNextInventory, $cleanupTimeout, &$failFirstDelete, $reuseWithBrokenDelete): Response {
            if ($method === 'DELETE') {
                if ($failFirstDelete || $reuseWithBrokenDelete) {
                    $failFirstDelete = false;
                    throw new \RuntimeException('DeepL did not receive the first DELETE.');
                }
                $id = basename($uri);
                $deleted[] = $id;
                unset($inventory[$id]);
                return new Response(204);
            }
            if ($method === 'GET') {
                if (str_contains($uri, '/existing/entries?')) {
                    return new Response(200, [], '{"dictionaries":[{"source_lang":"en","target_lang":"de","entries_format":"tsv","entries":"Service\tSupport"}]}');
                }
                if ($hideNextInventory && str_ends_with($uri, '/glossaries')) {
                    $hideNextInventory = false;
                    return new Response(200, [], json_encode(['glossaries' => [$inventory['existing']]], JSON_THROW_ON_ERROR));
                }
                $body = str_ends_with($uri, '/existing') ? $inventory['existing'] : ['glossaries' => array_values($inventory)];
                return new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR));
            }
            self::assertSame('POST', $method);
            if (count($inventory) > ($cleanupTimeout ? 1 : 0) && !$rename && !$timeout && !$lateVisibility) {
                return new Response(456);
            }

            $dictionary = $options['json']['dictionaries'][0];
            $id = 'new-' . $dictionary['target_lang'];
            $inventory[$id] = [
                'glossary_id' => $id,
                'name' => $options['json']['name'],
                'dictionaries' => [['source_lang' => $dictionary['source_lang'], 'target_lang' => $dictionary['target_lang'], 'entry_count' => 1]],
            ];
            if ($timeout) {
                $timeout = false;
                $hideNextInventory = $lateVisibility;
                throw new \RuntimeException('DeepL created the glossary but the response timed out.');
            }
            return new Response(201, [], json_encode($inventory[$id], JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store, 'off');
        $service->publish(12);
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
            'uid' => 13, 'pid' => 2, 'title' => 'French', 'source_language' => 'en', 'target_language' => 'fr',
        ]);
        (new TerminologyRepository($pool))->publish(13, [[
            'source_language' => 'en', 'target_language' => 'fr', 'source_term' => 'Service', 'target_term' => 'Assistance',
        ]]);

        if ($cleanupTimeout) {
            $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
                'uid' => 14, 'pid' => 2, 'title' => 'Spanish', 'source_language' => 'en', 'target_language' => 'es',
            ]);
            (new TerminologyRepository($pool))->publish(14, [[
                'source_language' => 'en', 'target_language' => 'es', 'source_term' => 'Service', 'target_term' => 'Asistencia',
            ]]);
        }
        $bindings = $pool->getConnectionForTable('tx_autotranslate_glossary_resource');
        $original = [];
        if ($existingBinding) {
            $terms = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Support']]);
            $original = [
                'fingerprint' => $store->contextFingerprint('example:fx', $terms), 'remote_id' => 'existing',
                'source_lang' => 'en', 'target_lang' => 'de', 'dictionary_checksum' => '',
            ];
            $bindings->insert('tx_autotranslate_glossary_resource', $original);
            $inventory['existing'] = [
                'glossary_id' => 'existing', 'name' => 'Existing glossary',
                'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1]],
            ];
        }
        $originalInventory = $inventory;
        $save = $this->siteConfigurationRequest('save', 'main', [
            'doSave' => 1,
            'data' => ['site' => [1 => [
                'identifier' => $rename ? 'renamed' : 'main', 'languages' => $cleanupTimeout ? '0,1,2,NEWes' : ($coreRejectsSave && !$rename ? '0,1' : '0,1,2'),
                'autotranslateGlossaryMode' => 'autotranslate',
            ]], 'site_language' => $cleanupTimeout ? ['NEWes' => [
                'languageId' => 3, 'title' => 'Spanish', 'locale' => 'es_ES.UTF-8', 'base' => '/es/', 'enabled' => 1, 'deeplTargetLang' => 'ES',
            ]] : []],
        ]);
        if ($coreRejectsSave) {
            $route = clone $save->getAttribute('route');
            $route->setOption('target', static function () use ($rename): ResponseInterface {
                self::assertTrue(GlossaryWriteLockProbe::publicationIsLocked());
                if ($rename) {
                    $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
                    GeneralUtility::makeInstance($writer)->rename('main', 'renamed');
                }
                // The Core can return a redirect without writing an invalid configuration.
                return new Response(303);
            });
            $save = $save->withAttribute('route', $route);
        }
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $middleware = new SiteGlossarySelection();
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        try {
            $GLOBALS['TYPO3_REQUEST'] = $save;
            $middleware->process($save, $this->siteConfigurationHandler());
            self::assertSame('off', $sites->getAllSites(false)[$rename ? 'renamed' : 'main']->getConfiguration()['autotranslateGlossaryMode']);
            $expectedDeleted = !$existingBinding ? ['new-de'] : (($rename || ($timedOut && !$lateVisibility)) ? ['new-fr'] : []);
            self::assertSame($cleanupTimeout ? [] : $expectedDeleted, $deleted);
            if ($lateVisibility || $cleanupTimeout) {
                self::assertSame(['existing', 'new-fr'], array_keys($inventory));
                self::assertSame($originalInventory['existing'], $inventory['existing']);
            } else {
                self::assertSame($originalInventory, $inventory);
            }
            $table = 'tx_autotranslate_glossary_resource';
            self::assertEquals($original === [] ? [] : [$original], $bindings->select(['*'], $table)->fetchAllAssociative());

            if ($publishInstead) {
                $nested = $sites->getAllSites(false)['nested']->getConfiguration();
                $nested['autotranslateGlossaryMode'] = 'autotranslate';
                if ($adoptPending) {
                    $nested['languages'][2][DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = 'new-fr';
                }
                $writerClass = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
                GeneralUtility::makeInstance($writerClass)->write('nested', $nested);
                $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
                    'uid' => 15, 'pid' => 5, 'title' => 'Nested terms', 'source_language' => 'en', 'target_language' => $reuseWithBrokenDelete ? 'de' : 'fr',
                ]);
                $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
                    'glossary' => 15, 'pid' => 5, 'source_term' => $reuseWithBrokenDelete ? 'Service' : 'Other',
                    'target_term' => $reuseWithBrokenDelete ? 'Support' : 'Autre',
                ]);
                $adopted = $inventory['new-fr'];
                try {
                    $service->publish(15);
                    self::assertFalse($adoptPending, 'The adopted glossary still uses the available DeepL slot.');
                } catch (\RuntimeException $error) {
                    if (!$adoptPending) {
                        throw $error;
                    }
                    self::assertSame(456, $error->getCode());
                }
                if ($reuseWithBrokenDelete) {
                    self::assertSame([], $deleted);
                    self::assertSame($adopted, $inventory['new-fr']);
                    self::assertSame($originalInventory['existing'], $inventory['existing']);
                    $binding = $bindings->select(['*'], $table, ['remote_id' => 'existing'])->fetchAssociative();
                    self::assertNotFalse($binding);
                    self::assertSame($original['fingerprint'], $binding['fingerprint']);
                    self::assertSame($original['source_lang'], $binding['source_lang']);
                    self::assertSame($original['target_lang'], $binding['target_lang']);
                    self::assertSame('existing', $store->getId('example:fx', new Terminology('EN', 'DE', [
                        ['source' => 'Service', 'target' => 'Support'],
                    ])));
                    return;
                }
                self::assertSame($adoptPending ? [] : ['new-fr'], $deleted);
                if ($adoptPending) {
                    self::assertSame($adopted, $inventory['new-fr']);
                    self::assertSame('new-fr', $sites->getAllSites(false)['nested']->getConfiguration()['languages'][2][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);
                } else {
                    $published = new Terminology('EN', 'FR', [['source' => 'Other', 'target' => 'Autre']]);
                    self::assertSame('new-fr', $store->getId('example:fx', $published));
                }
                self::assertSame($originalInventory['existing'], $inventory['existing']);
                self::assertEquals($original, $bindings->select(['*'], $table, ['remote_id' => 'existing'])->fetchAssociative());
            } elseif ((!$existingBinding && !$coreRejectsSave) || $lateVisibility || $cleanupTimeout) {
                $retry = $this->siteConfigurationRequest('save', 'main', [
                    'doSave' => 1,
                    'data' => ['site' => [1 => [
                        'identifier' => 'main', 'languages' => '0,2', 'autotranslateGlossaryMode' => 'autotranslate',
                    ]]],
                ]);
                $GLOBALS['TYPO3_REQUEST'] = $retry;
                $middleware->process($retry, $this->siteConfigurationHandler());
                self::assertSame('autotranslate', $sites->getAllSites(false)['main']->getConfiguration()['autotranslateGlossaryMode']);
                self::assertSame(($lateVisibility || $cleanupTimeout) ? ['existing', 'new-fr'] : ['new-fr'], array_keys($inventory));
                if ($lateVisibility || $cleanupTimeout) {
                    self::assertSame(['new-fr'], $deleted);
                    self::assertSame($originalInventory['existing'], $inventory['existing']);
                    self::assertEquals($original, $bindings->select(['*'], $table, ['remote_id' => 'existing'])->fetchAssociative());
                }
                self::assertSame('new-fr', $store->getId('example:fx', $service->effectiveTerminology(3, 2, 'EN', 'FR')));
            }
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
    }

    public function testFailedPublicationRollsBackNewDeepLGlossariesAndKeepsReusedBindings(): void
    {
        $this->assertPublicationRollback(false, false);
    }

    public function testFailedPublicationLeavesEarlierPendingGlossaryForLaterCleanup(): void
    {
        $this->assertPublicationRollback(true, false);
    }

    public function testFailedPublicationReconcilesOnlyItsOwnTimedOutPost(): void
    {
        $this->assertPublicationRollback(true, true);
    }

    public function testSynchronizeAndPublishRollsBackNewAuxiliaryGlossariesOnQuotaError(): void
    {
        $this->assertPublicationRollback(false, false, true);
    }

    public function testSynchronizeAndPublishPreservesSelectedGlossaryWhenTheUpdateFails(): void
    {
        $this->assertPublicationRollback(false, false, true, true);
    }

    public function testSynchronizeAndPublishRestoresSelectedGlossaryAfterLocalWriteFails(): void
    {
        $this->assertPublicationRollback(false, false, true, true, true);
    }

    public function testSynchronizeAndPublishRemovesOnlyTheAddedDictionaryAfterLocalWriteFails(): void
    {
        $this->assertAddedDictionaryRestoration(204, true);
    }

    public function testSynchronizeAndPublishConfirmsAnAlreadyRemovedDictionaryOnAnExistingGlossary(): void
    {
        $this->assertAddedDictionaryRestoration(404, true);
    }

    public function testSynchronizeAndPublishKeepsRestorationPendingWhenTheGlossaryIsMissing(): void
    {
        $this->assertAddedDictionaryRestoration(404, false);
    }

    private function assertAddedDictionaryRestoration(int $deleteStatus, bool $glossaryExists): void
    {
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::exactly(3))->method('request')->willReturnCallback(static function (
            string $uri, string $method
        ) use ($deleteStatus, $glossaryExists): Response {
            if ($method === 'PUT') {
                self::assertStringEndsWith('/existing/dictionaries', $uri);
                return new Response(200, [], '{"source_lang":"en","target_lang":"fr","entry_count":1}');
            }
            if ($method === 'GET') {
                self::assertStringEndsWith('/existing', $uri);
                return $glossaryExists
                    ? new Response(200, [], '{"glossary_id":"existing","dictionaries":[{"source_lang":"en","target_lang":"de"}]}')
                    : new Response(404);
            }
            self::assertSame('DELETE', $method);
            self::assertStringEndsWith('/existing/dictionaries?source_lang=en&target_lang=fr', $uri);
            return new Response($deleteStatus);
        });
        $store = new DeepLTerminologyStore($this->getConnectionPool(), $requests);
        $service = $this->setUpGlossaries(null, $store);
        $glossary = [
            'glossary_id' => 'existing', 'name' => 'Existing glossary',
            'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1]],
        ];
        $terms = new Terminology('EN', 'FR', [['source' => 'Service', 'target' => 'Assistance']]);
        $lock = $service->acquirePublicationLock();
        try {
            $comparison = $store->compare('example:fx', $glossary, $terms);
            try {
                $store->synchronize('example:fx', $glossary, $terms, $comparison, static function (): void {
                    throw new \RuntimeException('Local publication failed.');
                });
                self::fail('Expected publication to fail.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('Local publication failed.', $error->getMessage());
                if (!$glossaryExists) {
                    self::assertStringContainsString('DeepL has not confirmed the removal', $error->getMessage());
                }
            }
            self::assertSame('', $store->boundId('example:fx', $terms));
            self::assertSame(!$glossaryExists, $store->hasPendingSynchronizationRestoration(
                'existing', ['source_lang' => 'en', 'target_lang' => 'fr']
            ));
        } finally {
            $lock->release();
        }
    }

    public function testSynchronizeAndPublishDoesNotUpdateDeepLWhenTheBackupCannotBeSaved(): void
    {
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::once())->method('request')->willReturnCallback(static function (
            string $uri, string $method
        ): Response {
            self::assertSame('GET', $method);
            self::assertStringContainsString('/existing/entries?', $uri);
            return new Response(200, [], json_encode(['dictionaries' => [[
                'source_lang' => 'en', 'target_lang' => 'de', 'entries_format' => 'tsv', 'entries' => "Service\tOriginal",
            ]]], JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store);
        $pool->getConnectionForTable('sys_registry')->executeStatement(
            "CREATE TRIGGER reject_test_registry BEFORE INSERT ON sys_registry "
            . "WHEN NEW.entry_namespace = 'autotranslate.deeplSynchronizationRestorations' "
            . "BEGIN SELECT RAISE(ABORT, 'Test restoration registry failure'); END"
        );
        $glossary = [
            'glossary_id' => 'existing', 'name' => 'Existing glossary',
            'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1]],
        ];
        $terms = new Terminology('EN', 'DE', [['source' => 'Service', 'target' => 'Support']]);
        $lock = $service->acquirePublicationLock();
        try {
            $comparison = $store->compare('example:fx', $glossary, $terms);
            try {
                $store->synchronize('example:fx', $glossary, $terms, $comparison, static function (): void {
                    self::fail('Publication must stop before updating DeepL.');
                });
                self::fail('Expected saving the original dictionary to fail.');
            } catch (\Exception $error) {
                self::assertStringContainsString('Test restoration registry failure', $error->getMessage());
            }
            self::assertFalse($store->hasPendingSynchronizationRestoration('existing', $comparison['pair']));
            self::assertSame('', $store->boundId('example:fx', $terms));
        } finally {
            $lock->release();
        }
    }

    public function testSynchronizeAndPublishKeepsFailedRestorationPendingUntilDeepLRecovers(): void
    {
        $this->assertPublicationRollback(false, false, true, true, true, true);
    }

    private function assertPublicationRollback(
        bool $earlierPending, bool $timeout, bool $synchronize = false, bool $rejectSynchronization = false, bool $rejectLocalPublication = false, bool $retryRestoration = false
    ): void {
        $inventory = [];
        $deleted = [];
        $nextId = 0;
        $remainingRestorationFailures = $retryRestoration ? 2 : 0;
        $showEarlierGlossary = false;
        $earlierGlossary = [
            'glossary_id' => 'earlier-id', 'name' => 'previous-site-creation',
            'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'fr', 'entry_count' => 1]],
        ];
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$inventory, &$deleted, &$nextId, $earlierPending, $timeout, &$showEarlierGlossary, $earlierGlossary, $rejectSynchronization, $rejectLocalPublication, &$remainingRestorationFailures): Response {
            if ($method === 'GET') {
                if ($showEarlierGlossary) {
                    $inventory['earlier-id'] = $earlierGlossary;
                    $showEarlierGlossary = false;
                }
                $body = str_contains($uri, '/reusable/entries?')
                    ? ['dictionaries' => $inventory['reusable']['dictionaries']]
                    : ['glossaries' => array_values($inventory)];
                return new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR));
            }
            if ($method === 'DELETE') {
                $id = basename($uri);
                $deleted[] = $id;
                unset($inventory[$id]);
                return new Response(204);
            }
            if ($method === 'PUT' && $rejectSynchronization) {
                self::assertStringEndsWith('/reusable/dictionaries', $uri);
                if (!$rejectLocalPublication) {
                    return new Response(409);
                }
                if ($remainingRestorationFailures > 0 && str_contains($options['json']['entries'], 'Alter Dienst')) {
                    --$remainingRestorationFailures;
                    return new Response(503);
                }
                $dictionary = array_intersect_key($options['json'], ['source_lang' => true, 'target_lang' => true])
                    + ['entry_count' => 2] + $options['json'];
                $inventory['reusable']['dictionaries'] = [$dictionary];
                return new Response(200, [], json_encode($dictionary, JSON_THROW_ON_ERROR));
            }
            self::assertSame('POST', $method);
            if (!$rejectSynchronization && count($inventory) === 3) {
                $showEarlierGlossary = $earlierPending;
                return new Response(456);
            }

            $dictionary = $options['json']['dictionaries'][0];
            $id = 'resource-' . ++$nextId;
            $inventory[$id] = [
                'glossary_id' => $id,
                'name' => $options['json']['name'],
                'dictionaries' => [$dictionary + ['entry_count' => count(explode("\n", $dictionary['entries']))]],
            ];
            if ($timeout && $id === 'resource-2') {
                $showEarlierGlossary = $earlierPending;
                throw new \RuntimeException('DeepL created the glossary but its response was lost.');
            }
            return new Response(201, [], json_encode($inventory[$id], JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store);
        $service->publish(12);
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
            'uid' => 14, 'pid' => 4, 'title' => 'Page terms', 'source_language' => 'en', 'target_language' => 'de',
        ]);
        (new TerminologyRepository($pool))->publish(14, [[
            'source_language' => 'en', 'target_language' => 'de', 'source_term' => 'Service', 'target_term' => 'Kundendienst',
        ]]);

        $terms = new Terminology('EN', 'DE', [
            ['source' => 'Portal', 'target' => 'Portal'],
            ['source' => 'Service', 'target' => 'Dienst'],
        ]);
        $inventory['reusable'] = [
            'glossary_id' => 'reusable',
            'name' => 'AutoTranslate ' . $store->fingerprint('example:fx', $terms),
            'dictionaries' => [[
                'source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 2,
                'entries_format' => 'tsv', 'entries' => $rejectSynchronization ? "Portal\tPortal\nService\tAlter Dienst" : "Portal\tPortal\nService\tDienst",
            ]],
        ];
        $originalInventory = $inventory;
        $table = 'tx_autotranslate_glossary_resource';
        $connection = $pool->getConnectionForTable($table);
        $originalBinding = $connection->select(['*'], $table, ['remote_id' => 'resource-1'])->fetchAssociative();
        self::assertNotFalse($originalBinding);
        self::assertSame(3, $service->publish(10, true)['combinations']);
        $registry = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Registry::class);
        $namespace = 'autotranslate.deeplSiteGlossaryCreations';
        $profile = hash('sha256', 'example:fx');
        if ($earlierPending) {
            $registry->set($namespace, $profile, ['previous-site-creation' => true]);
        }
        $selection = [];
        $previousSelectedBinding = new Terminology('EN', 'DE', [
            ['source' => 'Portal', 'target' => 'Portal'],
            ['source' => 'Service', 'target' => 'Alter Dienst'],
        ]);
        if ($synchronize) {
            if ($rejectSynchronization) {
                $store->synchronize(
                    'example:fx', $inventory['reusable'], $previousSelectedBinding,
                    $store->compare('example:fx', $inventory['reusable'], $previousSelectedBinding)
                );
            }
            $combination = $store->contextFingerprint('example:fx', $terms);
            $comparison = $service->compareDeepL(10, 'example:fx', $combination, $inventory['reusable']);
            self::assertSame('', $comparison['blocked']);
            self::assertSame(!$rejectSynchronization, $comparison['matches']);
            $selection = [
                'apiKey' => 'example:fx', 'remoteId' => 'reusable',
                'combination' => $combination, 'fingerprint' => $comparison['fingerprint'],
            ];
            $registry->set($namespace, $profile, ['earlier-selected-glossary' => 'reusable']);
        }

        $glossaryConnection = $pool->getConnectionForTable(TerminologyRepository::GLOSSARY);
        $publishedBefore = null;
        if ($rejectLocalPublication) {
            (new TerminologyRepository($pool))->publish(10, array_map(static fn (array $entry): array => [
                'source_language' => 'en', 'target_language' => 'de',
                'source_term' => $entry['source'], 'target_term' => $entry['target'],
            ], $previousSelectedBinding->entries));
            $publishedBefore = $glossaryConnection->select(
                ['published_terms'], TerminologyRepository::GLOSSARY, ['uid' => 10]
            )->fetchOne();
            $glossaryConnection->executeStatement(
                "CREATE TRIGGER reject_test_publication BEFORE UPDATE OF published_terms ON tx_autotranslate_glossary "
                . "WHEN OLD.uid = 10 BEGIN SELECT RAISE(ABORT, 'Test publication storage failure'); END"
            );
        }
        try {
            $service->publish(10, false, $selection);
            self::fail('Expected the DeepL operation to fail.');
        } catch (\Exception $error) {
            if ($rejectLocalPublication) {
                self::assertStringContainsString('Test publication storage failure', $error->getMessage());
            } else {
                self::assertSame($rejectSynchronization ? 409 : ($timeout ? 0 : 456), $error->getCode());
            }
        }
        self::assertSame($publishedBefore, $glossaryConnection->select(
            ['published_terms'], TerminologyRepository::GLOSSARY, ['uid' => 10]
        )->fetchOne());
        self::assertSame($rejectSynchronization ? ['resource-3', 'resource-2'] : ['resource-2'], $deleted);
        if ($earlierPending) {
            if ($showEarlierGlossary) {
                $inventory['earlier-id'] = $earlierGlossary;
            }
            $originalInventory['earlier-id'] = $earlierGlossary;
            self::assertSame(['previous-site-creation' => true], $registry->get($namespace, $profile));
        }
        if ($retryRestoration) {
            $pair = ['source_lang' => 'en', 'target_lang' => 'de'];
            self::assertTrue($store->hasPendingSynchronizationRestoration('reusable', $pair));
            self::assertSame('reusable', $store->getId('example:fx', $previousSelectedBinding));
            self::assertSame("Portal\tPortal\nService\tDienst", $inventory['reusable']['dictionaries'][0]['entries']);
            $comparison = $service->compareDeepL(10, 'example:fx', $selection['combination'], $inventory['reusable']);
            self::assertTrue($comparison['restorationPending']);
            $selection['fingerprint'] = $comparison['fingerprint'];
            try {
                $service->publish(10, false, $selection);
                self::fail('Expected another DeepL restoration failure.');
            } catch (\RuntimeException $error) {
                self::assertSame(503, $error->getCode());
            }
            self::assertTrue($store->hasPendingSynchronizationRestoration('reusable', $pair));
            self::assertTrue($service->publish(10, false, $selection)['restored']);
            self::assertFalse($store->hasPendingSynchronizationRestoration('reusable', $pair));
            self::assertSame('reusable', $store->getId('example:fx', $previousSelectedBinding));
            self::assertSame($publishedBefore, $glossaryConnection->select(
                ['published_terms'], TerminologyRepository::GLOSSARY, ['uid' => 10]
            )->fetchOne());
            self::assertSame(3, $nextId);
        }
        self::assertSame($originalInventory, $inventory);
        self::assertSame($originalBinding, $connection->select(['*'], $table, ['remote_id' => 'resource-1'])->fetchAssociative());
        if ($synchronize) {
            self::assertSame(['earlier-selected-glossary' => 'reusable'], $registry->get($namespace, $profile));
            self::assertSame('', $store->boundId('example:fx', $terms));
            if ($rejectSynchronization) {
                self::assertSame('reusable', $store->getId('example:fx', $previousSelectedBinding));
                self::assertSame(0, $connection->count('*', $table, ['remote_id' => 'resource-3']));
            }
        } else {
            self::assertSame('reusable', $store->getId('example:fx', $terms));
        }
        self::assertSame(0, $connection->count('*', $table, ['remote_id' => 'resource-2']));
    }

    public function testSiteActivationPreparesAlreadyPublishedTermsBeforeSaving(): void
    {
        $quotaReached = true;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (string $uri, string $method, array $options) use (&$quotaReached): Response {
            self::assertSame('DeepL-Auth-Key example:fx', $options['headers']['Authorization']);
            if ($method === 'GET') {
                return new Response(200, [], '{"glossaries":[]}');
            }
            if ($quotaReached) {
                return new Response(456);
            }
            return new Response(201, [], json_encode([
                'glossary_id' => 'active', 'name' => $options['json']['name'],
                'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1]],
            ], JSON_THROW_ON_ERROR));
        });
        $store = new DeepLTerminologyStore($this->getConnectionPool(), $requests);
        putenv('AUTOTRANSLATE_TEST_GLOSSARY_KEY=example:fx');
        $service = $this->setUpGlossaries(null, $store, 'off', [], [], [], '%env(AUTOTRANSLATE_TEST_GLOSSARY_KEY)%');
        $service->publish(12);
        $this->withValidDeepLStatus(function () use ($service, $store, &$quotaReached): void {
            TranslationCacheService::getLanguageList('deepl_source_languages_' . md5('example:fx'), static fn (): array => [['English', 'EN']]);
            TranslationCacheService::getLanguageList('deepl_target_languages_' . md5('example:fx'), static fn (): array => [['German', 'DE'], ['French', 'FR']]);
            $request = $this->siteConfigurationRequest('save', 'main', [
                'doSave' => 1, '_savedok' => 1,
                'data' => ['site' => [1 => ['identifier' => 'main', 'languages' => '0,1,2', 'autotranslateGlossaryMode' => 'autotranslate', 'deeplAuthKey' => ' %env(AUTOTRANSLATE_TEST_GLOSSARY_KEY)% ']]],
            ]);
            $handler = $this->siteConfigurationHandler();
            $previous = $GLOBALS['TYPO3_REQUEST'] ?? null;
            $GLOBALS['TYPO3_REQUEST'] = $request;
            try {
                $middleware = new SiteGlossarySelection();
                $siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
                $middleware->process($request, $handler);
                self::assertSame('off', $siteFinder->getAllSites(false)['main']->getConfiguration()['autotranslateGlossaryMode']);
                $quotaReached = false;
                $middleware->process($request, $handler);
                self::assertSame('autotranslate', $siteFinder->getAllSites(false)['main']->getConfiguration()['autotranslateGlossaryMode']);
                self::assertSame('active', $store->getId('example:fx', $service->effectiveTerminology(3, 1, 'EN', 'DE')));
            } finally {
                putenv('AUTOTRANSLATE_TEST_GLOSSARY_KEY');
                $GLOBALS['TYPO3_REQUEST'] = $previous;
            }
        });
    }

    public function testRebindingSharedRevisionProtectsTheOtherSitesGlossaryLimit(): void
    {
        $resource = ['glossary_id' => 'new', 'name' => 'Other glossary', 'dictionaries' => [[
            'source_lang' => 'en', 'target_lang' => 'de', 'entry_count' => 1,
        ]]];
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (string $uri, string $method) use ($resource): Response {
            self::assertSame('GET', $method);
            return str_contains($uri, '/entries?')
                ? new Response(200, [], '{"dictionaries":[{"source_lang":"en","target_lang":"de","entries_format":"tsv","entries":"Service\tSupport"}]}')
                : new Response(200, [], json_encode(['glossaries' => [$resource]], JSON_THROW_ON_ERROR));
        });
        $pool = $this->getConnectionPool();
        $store = new DeepLTerminologyStore($pool, $requests);
        $service = $this->setUpGlossaries(null, $store, 'autotranslate', [1 => 'old,one,two,three'], [], [
            1 => 'old,one,two,three,four',
        ]);
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
            'uid' => 13, 'pid' => 5, 'title' => 'Nested terms', 'source_language' => 'en', 'target_language' => 'de',
        ]);
        $repository = new TerminologyRepository($pool);
        foreach ([12, 13] as $id) {
            $repository->publish($id, [[
                'source_language' => 'en', 'target_language' => 'de', 'source_term' => 'Service', 'target_term' => 'Support',
            ]]);
        }
        $key = 'example:fx';
        $terms = $service->effectiveTerminology(5, 1, 'EN', 'DE');
        $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
            'fingerprint' => $store->fingerprint($key, $terms), 'remote_id' => 'old', 'source_lang' => 'en', 'target_lang' => 'de',
        ]);
        $combination = array_key_first($service->deepLCombinations(12, $key));
        $comparison = $service->compareDeepL(12, $key, $combination, $resource);
        self::assertTrue($comparison['matches']);
        self::assertStringContainsString('Page 5, language 1.', $comparison['blocked']);
        try {
            $service->publish(12, false, [
                'apiKey' => $key, 'remoteId' => 'new', 'combination' => $combination, 'fingerprint' => $comparison['fingerprint'],
            ]);
            self::fail('Expected publication to protect the other site.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('This translation would use 6', $error->getMessage());
        }
        self::assertSame('old', $store->getId($key, $terms));
    }

    private function setUpGlossaries(
        ?RecordingTerminologyProvider $provider,
        ?DeepLTerminologyStore $store = null,
        string $glossaryMode = 'autotranslate',
        array $deepLSelections = [],
        array $deepLTargetLanguages = [],
        array $nestedDeepLSelections = [],
        string $apiKey = 'example:fx'
    ): ManagedGlossaryService {
        if ($provider !== null) {
            GeneralUtility::getContainer()->set(RecordingTerminologyProvider::class, $provider);
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass'] = RecordingTerminologyProvider::class;
        }
        if ($store !== null) {
            GeneralUtility::getContainer()->set(DeepLTerminologyStore::class, $store);
        }
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['caching'] = '1';

        $pages = $this->getConnectionPool()->getConnectionForTable('pages');
        foreach ([
            [1, 0, 'Main', 1], [2, 1, 'Support', 0], [3, 2, 'Help', 0], [4, 1, 'Other', 0],
            [5, 2, 'Nested site', 1], [20, 0, 'Glossaries', 0],
        ] as [$uid, $pid, $title, $root]) {
            $pages->insert('pages', ['uid' => $uid, 'pid' => $pid, 'title' => $title, 'is_siteroot' => $root, 'doktype' => $uid === 20 ? 254 : 1]);
        }
        $siteWriter = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        $writer = GeneralUtility::makeInstance($siteWriter);
        $defaults = [
            'autotranslateGlossaryMode' => $glossaryMode,
            'deeplAuthKey' => $apiKey,
            'autotranslateTtContentEnabled' => true,
            'autotranslateTtContentTextfields' => 'header',
            'languages' => [
                ['title' => 'English', 'enabled' => true, 'languageId' => 0, 'base' => '/', 'locale' => 'en_US.UTF-8', 'deeplSourceLang' => 'EN'],
                ['title' => 'German', 'enabled' => true, 'languageId' => 1, 'base' => '/de/', 'locale' => 'de_DE.UTF-8', 'deeplTargetLang' => 'DE'],
                ['title' => 'French', 'enabled' => true, 'languageId' => 2, 'base' => '/fr/', 'locale' => 'fr_FR.UTF-8', 'deeplTargetLang' => 'FR'],
            ],
        ];
        foreach ($deepLSelections as $languageId => $ids) {
            $defaults['languages'][$languageId][DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = $ids;
        }
        foreach ($deepLTargetLanguages as $languageId => $code) {
            $defaults['languages'][$languageId]['deeplTargetLang'] = $code;
        }
        $writer->write('main', ['rootPageId' => 1, 'base' => 'https://example.test/', 'autotranslateGlobalGlossaries' => '10'] + $defaults);
        foreach ($nestedDeepLSelections as $languageId => $ids) {
            $defaults['languages'][$languageId][DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = $ids;
        }
        $writer->write('nested', ['rootPageId' => 5, 'base' => 'https://nested.example.test/'] + $defaults);

        $glossaries = $this->getConnectionPool()->getConnectionForTable(TerminologyRepository::GLOSSARY);
        foreach ([[10, 20, 1], [11, 1, 0], [12, 2, 0]] as [$uid, $pid, $global]) {
            $glossaries->insert(TerminologyRepository::GLOSSARY, [
                'uid' => $uid, 'pid' => $pid, 'title' => 'Terms', 'is_global' => $global,
                'source_language' => 'en', 'target_language' => 'de',
            ]);
        }
        $entries = $this->getConnectionPool()->getConnectionForTable(TerminologyRepository::ENTRY);
        foreach ([[10, 20, 'Portal', 'Portal'], [10, 20, 'Service', 'Dienst'], [11, 1, 'Service', 'Dienstleistung'], [12, 2, 'Service', 'Support']] as [$glossary, $pid, $source, $target]) {
            $entries->insert(TerminologyRepository::ENTRY, [
                'glossary' => $glossary, 'pid' => $pid, 'source_term' => $source, 'target_term' => $target,
            ]);
        }
        $this->getConnectionPool()->getConnectionForTable('be_users')->insert('be_users', ['uid' => 1, 'username' => 'admin', 'admin' => 1]);
        $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($GLOBALS['BE_USER']);
        $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 31, 'pid' => 3, 'CType' => 'text', 'header' => 'Service',
        ]);

        return GeneralUtility::makeInstance(ManagedGlossaryService::class);
    }

    private function withValidDeepLStatus(callable $test): void
    {
        $cache = new \ReflectionProperty(DeeplApiHelper::class, 'apiKeyCheckCache');
        if (PHP_VERSION_ID < 80100) {
            $cache->setAccessible(true);
        }
        $previous = $cache->getValue();
        $cache->setValue(null, ['example:fx' => [
            'isValid' => true, 'usage' => null, 'charactersLeft' => null, 'error' => null, 'warning' => null,
        ]]);
        try {
            $test();
        } finally {
            $cache->setValue(null, $previous);
        }
    }
}

final class RecordingTerminologyProvider implements TerminologyTranslationProviderInterface
{
    public array $prepared = [];
    public bool $requiresPreparedTerminology = false;
    public bool $failPreparation = false;
    private array $terms = [];

    public function prepareTerminology(Terminology $terminology): void
    {
        if ($this->failPreparation) {
            throw new \Exception('The provider could not prepare the dictionary.');
        }
        $this->prepared[] = $terminology;
    }

    public function withTerminology(Terminology $terminology): TranslationProviderInterface
    {
        if ($this->requiresPreparedTerminology && !in_array($terminology->fingerprint(), array_map(
            static fn (Terminology $prepared): string => $prepared->fingerprint(),
            $this->prepared
        ), true)) {
            throw new \RuntimeException('The provider has no prepared dictionary for the effective terms.');
        }
        $copy = clone $this;
        $copy->terms = array_column($terminology->entries, 'target', 'source');
        return $copy;
    }

    public function translate(array $texts, ?string $sourceLanguage, string $targetLanguage, bool $html = false): array
    {
        return array_map(fn (string $text): TranslatedText => new TranslatedText($this->terms[$text] ?? $text), $texts);
    }

    public function getLanguages(string $type): array
    {
        return [['English', 'EN'], ['German', 'DE']];
    }

    public function getCacheIdentifier(): string
    {
        return 'recording';
    }
}


final class GlossaryMoveInterleaving implements SingletonInterface
{
    private string $table;
    private int $id;
    private \Closure $interleave;
    public bool $ran = false;

    public function __construct(string $table, int $id, \Closure $interleave)
    {
        $this->table = $table;
        $this->id = $id;
        $this->interleave = $interleave;
    }

    public function moveRecord(string $table, $id): void
    {
        if (!$this->ran && $table === $this->table && (int)$id === $this->id) {
            $this->ran = true;
            ($this->interleave)();
        }
    }
}

final class GlossaryWriteLockProbe implements SingletonInterface
{
    public array $lockedPages = [];
    public array $lockedGlossaries = [];
    public array $lockedAssignments = [];

    public function moveRecord(string $table, $id): void
    {
        if ($table === 'pages' && self::publicationIsLocked()) {
            $this->lockedPages[] = (int)$id;
        }
    }

    public function processDatamap_postProcessFieldArray(string $status, string $table, $id, array $fields): void
    {
        if ($status === 'update' && $table === TerminologyRepository::GLOSSARY && !empty($fields['hidden'])
            && self::publicationIsLocked()) {
            $this->lockedGlossaries[] = (int)$id;
        }
        if ($table === 'pages' && isset($fields[TerminologyRepository::PAGE_RELATION]) && self::publicationIsLocked()) {
            $this->lockedAssignments[] = (int)$id;
        }
    }

    public function processCmdmap_deleteAction(string $table, $id, array $record, bool $processed): void
    {
        if ($table === TerminologyRepository::GLOSSARY && !$processed && self::publicationIsLocked()) {
            $this->lockedGlossaries[] = (int)$id;
        }
    }

    public static function publicationIsLocked(): bool
    {
        $locker = GeneralUtility::makeInstance(LockFactory::class)->createLocker('autotranslate-terminology-publish');
        try {
            if ($locker->acquire(LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK)) {
                $locker->release();
                return false;
            }
        } catch (LockAcquireWouldBlockException $error) {
            return true;
        }
        return true;
    }
}
