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
use ThieleUndKlose\Autotranslate\Utility\DeeplApiHelper;
use ThieleUndKlose\Autotranslate\Utility\Records;
use ThieleUndKlose\Autotranslate\Utility\Translator;
use TYPO3\CMS\Backend\Controller\SiteConfigurationController;
use TYPO3\CMS\Backend\Controller\SiteInlineAjaxController;
use TYPO3\CMS\Backend\Form\FormDataCompiler;
use TYPO3\CMS\Backend\Form\FormDataGroup\TcaDatabaseRecord;
use TYPO3\CMS\Backend\Routing\Router;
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
use TYPO3\CMS\Core\Site\SiteFinder;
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
            return new Response(200, [], json_encode(['glossaries' => [
                ['name' => 'Help in German', 'glossary_id' => 'german', 'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de-CH']]],
                ['name' => 'Other German terms', 'glossary_id' => 'more-german', 'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de']]],
                ['name' => 'Germany only', 'glossary_id' => 'germany-only', 'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'de-DE']]],
                ['name' => 'Help in French', 'glossary_id' => 'french', 'dictionaries' => [['source_lang' => 'en', 'target_lang' => 'fr']]],
                ['name' => 'Reverse only', 'glossary_id' => 'reverse', 'dictionaries' => [['source_lang' => 'de', 'target_lang' => 'en']]],
            ]], JSON_THROW_ON_ERROR));
        });
        $this->setUpGlossaries(null, new DeepLTerminologyStore($this->getConnectionPool(), $requests), 'autotranslate', [
            1 => ['german', 'missing'],
            2 => 'french',
        ], [1 => 'DE-CH']);
        $this->withValidDeepLStatus(function (): void {
            TranslationCacheService::getLanguageList('deepl_source_languages_' . md5('example:fx'), static fn (): array => [['English', 'EN']]);
            TranslationCacheService::getLanguageList('deepl_target_languages_' . md5('example:fx'), static fn (): array => [['German (CH)', 'DE-CH'], ['French', 'FR']]);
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
                    'data' => [
                        'site' => [1 => ['identifier' => 'main', 'languages' => '0,1,2', 'baseVariants' => '', 'errorHandling' => '']],
                        'site_language' => $rows,
                    ],
                ]);
                $handler = new class ($controller, $legacy) implements RequestHandlerInterface {
                    private SiteConfigurationController $controller;
                    private bool $legacy;

                    public function __construct(SiteConfigurationController $controller, bool $legacy)
                    {
                        $this->controller = $controller;
                        $this->legacy = $legacy;
                    }

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        return $this->legacy ? $this->controller->handleRequest($request) : $this->controller->saveAction($request);
                    }
                };
                $middleware = new SiteGlossarySelection();
                $saveResponse = $middleware->process($saveRequest, $handler);
                self::assertTrue(in_array($saveResponse->getStatusCode(), [302, 303], true));
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame(['german', 'more-german'], $saved[1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);
                self::assertSame('french', $saved[2][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);

                $body = $saveRequest->getParsedBody();
                $withVariant = $body;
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
                $field = DeepLTerminologyStore::SITE_LANGUAGE_FIELD;
                $body['data']['site_language'][1][$field] = 'one,two,three,four,five';
                $middleware->process($saveRequest->withParsedBody($body), $handler);
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame(['german', 'more-german'], $saved[1][$field]);

                $body['data']['site_language'][1][$field] = 'one,two,three,four,german';
                $middleware->process($saveRequest->withParsedBody($body), $handler);
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame(['one', 'two', 'three', 'four', 'german'], $saved[1][$field]);
                self::assertSame([], $sites->getAllSites(false)['main']->getConfiguration()['baseVariants'] ?? []);

                $body['data']['site_language'][1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = '';
                $middleware->process($saveRequest->withParsedBody($body), $handler);
                $saved = $sites->getAllSites(false)['main']->getConfiguration()['languages'];
                self::assertSame([], $saved[1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD]);

                // French remains collapsed when German is removed from the site.
                $body['data']['site'][1]['languages'] = '0,2';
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
        $rejectPreparation = true;
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([$table => [11 => ['hidden' => 1]]], []);
        $handler->process_datamap();
        self::assertNotEmpty($handler->errorLog);
        self::assertNotNull($repository->find(11));
        self::assertSame('remote-2', $store->getId('example:fx', $service->effectiveTerminology(3, 1, 'EN', 'DE')));

        $rejectPreparation = false;
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([$table => [11 => ['hidden' => 1]]], []);
        $handler->process_datamap();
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

        foreach ([true, false] as $quotaReached) {
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            $handler->start(['pages' => [3 => [TerminologyRepository::PAGE_RELATION => 'tx_autotranslate_glossary_13']]], []);
            $handler->process_datamap();
            $terms = $service->effectiveTerminology(3, 1, 'EN', 'DE');
            self::assertSame($quotaReached, $handler->errorLog !== []);
            self::assertCount($quotaReached ? 1 : 2, $terms->entries);
            self::assertSame($quotaReached ? 'remote-1' : 'remote-2', $store->getId('example:fx', $terms));
        }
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


    public function testMovingPagePreparesNewInheritedDictionary(): void
    {
        $count = 0;
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (string $uri, string $method, array $options) use (&$count): Response {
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
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
            TerminologyRepository::ENTRY, ['source_term' => 'Account', 'target_term' => 'Konto'], ['glossary' => 12]
        );
        $service->publish(11);
        $service->publish(12);
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], ['pages' => [3 => ['move' => 4]]]);
        $handler->process_cmdmap();
        self::assertSame([], $handler->errorLog);
        self::assertSame(4, (int)Records::getRecord('pages', 3)['pid']);
        $cache = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Cache\CacheManager::class);
        $cache->getCache('runtime')->flush();
        $cache->getCache('rootline')->flush();
        if (method_exists(\TYPO3\CMS\Core\Utility\RootlineUtility::class, 'purgeCaches')) {
            \TYPO3\CMS\Core\Utility\RootlineUtility::purgeCaches();
        }
        try {
            $terms = $service->effectiveTerminology(3, 1, 'EN', 'DE');
            self::assertCount(2, $terms->entries);
            self::assertSame('remote-3', $store->getId('example:fx', $terms));
        } finally {
            if (method_exists(\TYPO3\CMS\Core\Utility\RootlineUtility::class, 'purgeCaches')) {
                \TYPO3\CMS\Core\Utility\RootlineUtility::purgeCaches();
            }
        }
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
            $legacy = (new Typo3Version())->getMajorVersion() < 12;
            $router = GeneralUtility::makeInstance(Router::class);
            $route = $router->match($router->getRouteCollection()->get($legacy ? 'site_configuration' : 'site_configuration.save')->getPath());
            $request = (new ServerRequest('https://example.test/typo3' . $route->getPath(), 'POST'))
                ->withQueryParams(['site' => 'main', 'action' => 'save'])
                ->withAttribute('route', $route)
                ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
                ->withParsedBody([
                    'doSave' => 1, '_savedok' => 1,
                    'data' => ['site' => [1 => ['identifier' => 'main', 'languages' => '0,1,2', 'autotranslateGlossaryMode' => 'autotranslate', 'deeplAuthKey' => '%env(AUTOTRANSLATE_TEST_GLOSSARY_KEY)%']]],
                ]);
            $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
            $handler = new class ($legacy) implements RequestHandlerInterface {
                private bool $legacy;

                public function __construct(bool $legacy)
                {
                    $this->legacy = $legacy;
                }

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    $locker = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Locking\LockFactory::class)
                        ->createLocker('autotranslate-terminology-publish');
                    try {
                        $locked = $locker->acquire(
                            \TYPO3\CMS\Core\Locking\LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE
                            | \TYPO3\CMS\Core\Locking\LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK
                        );
                        if ($locked) {
                            $locker->release();
                            ManagedGlossaryTest::fail('The publication lock must cover the site write.');
                        }
                    } catch (\TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException $error) {
                        // A concurrent publication has to wait until the configuration is on disk.
                    }
                    $controller = GeneralUtility::makeInstance(SiteConfigurationController::class);
                    return $this->legacy ? $controller->handleRequest($request) : $controller->saveAction($request);
                }
            };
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
    private array $terms = [];

    public function prepareTerminology(Terminology $terminology): void
    {
        $this->prepared[] = $terminology;
    }

    public function withTerminology(Terminology $terminology): TranslationProviderInterface
    {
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
