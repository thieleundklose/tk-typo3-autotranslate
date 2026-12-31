<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Tests\Functional\Utility;

use GuzzleHttp\Psr7\Response;
use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use ThieleUndKlose\Autotranslate\Service\GlossaryPermissions;
use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;
use ThieleUndKlose\Autotranslate\Translation\GlossaryMode;
use ThieleUndKlose\Autotranslate\Translation\Terminology;
use ThieleUndKlose\Autotranslate\Utility\Records;
use ThieleUndKlose\Autotranslate\Utility\Translator;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Core\Bootstrap;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class GlossaryModuleTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'frontend'];
    protected array $testExtensionsToLoad = [
        'thieleundklose/autotranslate',
        '../../Tests/Functional/Fixtures/Extensions/deepltranslate_glossary',
    ];

    public function testSecondSiteUsesSelectedDeepLGlossaryWithAutomaticMode(): void
    {
        $pool = $this->getConnectionPool();
        $writer = GeneralUtility::makeInstance(class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class);
        foreach ([901 => GlossaryMode::NATIVE, 902 => 'automatic'] as $root => $mode) {
            $pool->getConnectionForTable('pages')->insert('pages', [
                'uid' => $root, 'pid' => 0, 'is_siteroot' => 1, 'title' => 'Site ' . $root, 'doktype' => 1,
            ]);
            $german = ['title' => 'German', 'languageId' => 1, 'enabled' => true, 'base' => '/de/', 'locale' => 'de_DE.UTF-8', 'deeplTargetLang' => 'DE'];
            if ($root === 902) {
                $german[DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = 'site-one-glossary';
            }
            $writer->write('site-' . $root, [
                'rootPageId' => $root, 'base' => 'https://site-' . $root . '.example.test/', 'deeplAuthKey' => 'example:fx',
                'autotranslateGlossaryMode' => $mode, 'autotranslateTtContentEnabled' => true, 'autotranslateTtContentTextfields' => 'header',
                'languages' => [
                    ['title' => 'English', 'languageId' => 0, 'enabled' => true, 'base' => '/', 'locale' => 'en_US.UTF-8', 'deeplSourceLang' => 'EN'],
                    $german,
                ],
            ]);
        }
        $pool->getConnectionForTable('be_users')->insert('be_users', ['uid' => 1, 'username' => 'admin', 'admin' => 1]);
        $this->selectEditor(1);
        $pool->getConnectionForTable('tt_content')->insert('tt_content', ['uid' => 910, 'pid' => 902, 'CType' => 'text', 'header' => 'dog']);
        $sites = GeneralUtility::makeInstance(SiteFinder::class)->getAllSites(false);
        self::assertSame(GlossaryMode::OFF, ManagedGlossaryService::mode($sites['site-902']->getConfiguration()));

        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::exactly(2))->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ): Response {
            if ($method === 'GET') {
                self::assertStringEndsWith('/site-one-glossary/entries?source_lang=en&target_lang=de', $uri);
                return new Response(200, [], '{"dictionaries":[{"source_lang":"en","target_lang":"de","entries_format":"tsv","entries":"dog\tumschlag"}]}');
            }
            self::assertSame(['site-one-glossary'], $options['json']['glossary_ids']);
            self::assertSame(['dog'], $options['json']['text']);
            self::assertSame('1', $options['json']['split_sentences']);
            return new Response(200, [], '{"translations":[{"text":"umschlag","detected_source_language":"EN"}]}');
        });
        GeneralUtility::getContainer()->set(RequestFactory::class, $requests);
        GeneralUtility::getContainer()->set(DeepLTerminologyStore::class, new DeepLTerminologyStore($pool, $requests));
        $translator = GeneralUtility::makeInstance(Translator::class, 902);
        $providerStatus = new \ReflectionProperty(Translator::class, 'providerStatus');
        if (PHP_VERSION_ID < 80100) {
            $providerStatus->setAccessible(true);
        }
        $providerStatus->setValue($translator, ['error' => null, 'isValid' => true, 'charactersLeft' => null]);
        $result = $translator->translateWithResult('tt_content', 910, null, '1');
        self::assertFalse($result->hasErrors(), $result->getErrorSummary());
        self::assertSame('umschlag', Records::getRecordTranslation('tt_content', 910, 1)['header']);
        self::assertStringContainsString('Existing DeepL glossaries', $this->backendAction([], ['id' => 902]));
    }

    public function testGlossaryModuleOpensWithoutASelectedPage(): void
    {
        $this->getConnectionPool()->getConnectionForTable('be_users')->insert('be_users', [
            'uid' => 1, 'username' => 'admin', 'admin' => 1,
        ]);
        $this->selectEditor(1);

        $html = $this->backendAction([], ['id' => 0]);

        self::assertStringContainsString('Choose a page with a glossary', $html);
        self::assertStringContainsString('title="Reload"', $html);
        self::assertStringContainsString('typo3-copy-to-clipboard', $html);
        self::assertStringNotContainsString('AutoTranslate glossaries \\u00b7', $html);
    }

    public function testDocHeaderNavigatesBetweenViewsAndKeepsTheSelectedGlossary(): void
    {
        $pool = $this->getConnectionPool();
        $pages = $pool->getConnectionForTable('pages');
        $pages->insert('pages', ['uid' => 1, 'pid' => 0, 'is_siteroot' => 1, 'title' => 'Home', 'doktype' => 1]);
        $pages->insert('pages', ['uid' => 2, 'pid' => 1, 'title' => 'Child', 'doktype' => 1]);
        $siteWriter = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($siteWriter)->write('navigation', [
            'rootPageId' => 1, 'base' => 'https://example.test/', 'deeplAuthKey' => 'example:fx',
            'autotranslateGlossaryMode' => 'autotranslate',
            'languages' => [
                ['title' => 'German', 'languageId' => 0, 'enabled' => true, 'base' => '/', 'locale' => 'de_DE.UTF-8', 'deeplSourceLang' => 'DE'],
                ['title' => 'English', 'languageId' => 1, 'enabled' => true, 'base' => '/en/', 'locale' => 'en_GB.UTF-8', 'deeplTargetLang' => 'EN-GB'],
            ],
        ]);
        $pool->getConnectionForTable('be_users')->insert('be_users', ['uid' => 1, 'username' => 'admin', 'admin' => 1]);
        $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($GLOBALS['BE_USER']);
        foreach ([10 => 1, 11 => 2, 12 => 2] as $uid => $pid) {
            $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
                'uid' => $uid, 'pid' => $pid, 'title' => 'Glossary ' . $uid, 'source_language' => 'de', 'target_language' => 'en',
            ]);
            $entry = ['source_term' => 'Begriff ' . $uid, 'target_term' => 'Term ' . $uid];
            $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
                'glossary' => $uid, 'pid' => $pid,
            ] + $entry);
            (new TerminologyRepository($pool))->publish($uid, [['source_language' => 'de', 'target_language' => 'en'] + $entry]);
        }
        $calls = [];
        $remoteAvailable = true;
        $createdGlossary = null;
        $entries = "Begriff 10\tTerm 10\nBegriff 11\tTerm 11\nBegriff 12\tTerm 12";
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::exactly(8))->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$calls, &$remoteAvailable, &$createdGlossary, $entries): Response {
            $calls[] = $method;
            if ($method === 'POST') {
                self::assertFalse($remoteAvailable);
                self::assertSame($entries, $options['json']['dictionaries'][0]['entries']);
                $createdGlossary = [
                    'glossary_id' => 'recreated', 'name' => $options['json']['name'],
                    'dictionaries' => [['source_lang' => 'de', 'target_lang' => 'en', 'entry_count' => 3]],
                ];
                return new Response(201, [], json_encode($createdGlossary, JSON_THROW_ON_ERROR));
            }
            if ($createdGlossary !== null) {
                $body = str_contains($uri, '/glossaries/recreated/entries?')
                    ? ['dictionaries' => [$createdGlossary['dictionaries'][0] + ['entries_format' => 'tsv', 'entries' => $entries]]]
                    : ['glossaries' => [$createdGlossary]];
                return new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR));
            }
            if (!$remoteAvailable) {
                return str_ends_with($uri, '/glossaries/remote')
                    ? new Response(404)
                    : new Response(200, [], '{"glossaries":[]}');
            }
            if (str_contains($uri, '/entries?')) {
                return new Response(200, [], '{"dictionaries":[{"source_lang":"de","target_lang":"en","entries_format":"tsv","entries":"Begriff 12\tExample"}]}');
            }
            return new Response(200, [], '{"glossaries":[{"glossary_id":"remote","name":"Glossary","dictionaries":[{"source_lang":"de","target_lang":"en","entry_count":1}]}]}');
        });
        $store = new DeepLTerminologyStore($pool, $requests);
        GeneralUtility::getContainer()->set(DeepLTerminologyStore::class, $store);

        $html = $this->backendAction(['target' => 12], ['id' => 2]);
        $menu = $this->menuLinks($html, 'glossaries');
        self::assertStringContainsString('id="term-source"', $html);
        self::assertStringNotContainsString('id="glossary-language"', $html);
        self::assertStringNotContainsString('id="deepl-remote"', $html);
        self::assertSame([], $calls);
        self::assertSame('12', $menu['sync']['glossary']);
        self::assertSame('2', $menu['sync']['id']);
        $html = $this->backendAction([], $menu['sync']);
        $menu = $this->menuLinks($html, 'sync');
        self::assertStringContainsString('The dictionaries differ.', $html);
        self::assertStringContainsString('Publication preview</summary>', $html);
        self::assertStringContainsString('DeepL account (1)</summary>', $html);
        self::assertMatchesRegularExpression('/<select id="deepl-remote"[^>]*data-action-submit="\$form"/', $html);
        self::assertStringNotContainsString('id="term-source"', $html);
        self::assertSame(['GET', 'GET'], $calls);
        $html = $this->backendAction([], $menu['effective']);
        $menu = $this->menuLinks($html, 'effective');
        self::assertStringContainsString('>Inherited</span>', $html);
        self::assertStringContainsString('>Local</span>', $html);
        self::assertStringNotContainsString('id="glossary-publish"', $html);
        self::assertSame('1', $menu['glossaries']['targetLanguage']);
        $html = $this->backendAction([], $menu['glossaries']);
        $this->menuLinks($html, 'glossaries');
        self::assertStringContainsString('<option value="12" selected>Glossary 12', $html);
        self::assertSame(['GET', 'GET'], $calls);
        $html = $this->backendAction([], ['id' => 2, 'glossaryView' => 'unknown']);
        $this->menuLinks($html, 'glossaries');

        $effective = new Terminology('DE', 'EN-GB', array_map(
            static fn (int $id): array => ['source' => 'Begriff ' . $id, 'target' => 'Term ' . $id],
            [10, 11, 12]
        ));
        $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
            'fingerprint' => $store->fingerprint('example:fx', $effective), 'remote_id' => 'remote',
            'source_lang' => 'de', 'target_lang' => 'en',
        ]);
        $remoteAvailable = false;
        $syncQuery = ['id' => 2, 'glossary' => 12, 'glossaryView' => 'sync'];
        $html = $this->backendAction([], $syncQuery);
        self::assertStringContainsString('At least one linked DeepL glossary is missing', $html);
        self::assertStringContainsString('Publish glossary again', $html);
        self::assertSame('remote', $store->boundId('example:fx', $effective));
        $html = $this->backendAction(['operation' => 'publish', 'target' => 12], $syncQuery);
        self::assertStringContainsString('Glossary published.', $html);
        self::assertSame('recreated', $store->boundId('example:fx', $effective));
        self::assertSame(['GET', 'GET', 'GET', 'GET', 'GET', 'POST', 'GET', 'GET'], $calls);
        self::assertStringContainsString('The entries match.', $html);
        self::assertSame('12', $this->menuLinks($html, 'sync')['sync']['glossary']);
    }

    private function menuLinks(string $html, string $active): array
    {
        self::assertSame(1, preg_match('/<select[^>]*name="autotranslateGlossaryView"[^>]*>.*?<\/select>/s', $html, $menu));
        if ((new Typo3Version())->getMajorVersion() < 12) {
            self::assertStringContainsString('aria-label="View"', $menu[0]);
            self::assertDoesNotMatchRegularExpression('/\bView\s*<select[^>]*name="autotranslateGlossaryView"/s', $html);
        }
        self::assertStringContainsString('data-global-event="change" data-action-navigate="$value"', $menu[0]);
        self::assertSame(3, preg_match_all('/<option value="([^"]+)"([^>]*)>([^<]+)<\/option>/', $menu[0], $options, PREG_SET_ORDER));
        self::assertSame(['Glossaries', 'Synchronization', 'Effective terminology'], array_column($options, 3));
        self::assertMatchesRegularExpression('/<a [^>]*href="[^"]*glossaryView=' . $active . '[^"]*"[^>]*title="Reload"/', $html);
        self::assertMatchesRegularExpression('/<typo3-copy-to-clipboard [^>]*glossaryView=' . $active . '/', $html);
        self::assertStringContainsString('glossaryView\u0022:\u0022' . $active . '\u0022', $html);
        $links = [];
        foreach ($options as $option) {
            parse_str((string)parse_url(html_entity_decode($option[1]), PHP_URL_QUERY), $query);
            self::assertSame($active === $query['glossaryView'], str_contains($option[2], 'selected'));
            $links[$query['glossaryView']] = $query;
        }
        return $links;
    }

    public function testBackendReplacesWebVisionGlossaryOnlyAfterConfirmationAndRecoversAfterAnUncertainCreate(): void
    {
        $pool = $this->getConnectionPool();
        $pages = $pool->getConnectionForTable('pages');
        $pages->insert('pages', ['uid' => 1, 'pid' => 0, 'is_siteroot' => 1, 'title' => 'Home', 'doktype' => 1]);
        $pages->insert('pages', ['uid' => 2, 'pid' => 1, 'title' => 'WebVision terms', 'doktype' => 254, 'module' => 'glossary']);
        $siteWriter = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($siteWriter)->write('webvision-integration', [
            'rootPageId' => 1, 'base' => 'https://example.test/',
            'deeplAuthKey' => 'example:fx',
            'autotranslateGlossaryMode' => GlossaryMode::NATIVE,
            'autotranslateGlobalGlossaries' => '29',
            'languages' => [
                ['title' => 'German', 'languageId' => 0, 'enabled' => true, 'base' => '/', 'locale' => 'de_DE.UTF-8', 'deeplSourceLang' => 'DE'],
                ['title' => 'English', 'languageId' => 1, 'enabled' => true, 'base' => '/en/', 'locale' => 'en_GB.UTF-8', 'deeplTargetLang' => 'EN-GB'],
                ['title' => 'French', 'languageId' => 2, 'enabled' => true, 'base' => '/fr/', 'locale' => 'fr_FR.UTF-8', 'deeplTargetLang' => 'FR'],
            ],
        ]);
        $pool->getConnectionForTable('be_users')->insert('be_users', ['uid' => 1, 'username' => 'admin', 'admin' => 1]);
        $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($GLOBALS['BE_USER']);
        if ((new Typo3Version())->getMajorVersion() >= 12) {
            $writes = [];
            $remoteId = 'remote';
            $remoteName = 'DeepL test glossary';
            $entriesByPair = ['de:en' => "Anmeldung\tSign in\nKundenportal\tcustomer portal", 'de:fr' => "Anmeldung\tConnexion"];
            $requests = $this->createMock(RequestFactory::class);
            $requests->method('request')->willReturnCallback(static function (string $uri, string $method, array $options) use (&$writes, &$remoteId, &$remoteName, &$entriesByPair): Response {
                if ($method === 'DELETE') {
                    self::assertStringEndsWith('/glossaries/remote', $uri);
                    self::assertSame('remote', $remoteId);
                    $writes[] = $method;
                    $remoteId = '';
                    return new Response(204);
                }
                if ($method === 'POST') {
                    self::assertSame('', $remoteId);
                    $writes[] = $method;
                    $remoteId = 'replacement';
                    $remoteName = $options['json']['name'];
                    $entriesByPair = [];
                    foreach ($options['json']['dictionaries'] as $dictionary) {
                        $entriesByPair[$dictionary['source_lang'] . ':' . $dictionary['target_lang']] = $dictionary['entries'];
                    }
                    self::assertSame(['de:en' => "Anmeldung\tSign in\nKundenportal\tcustomer centre", 'de:fr' => "Anmeldung\tConnexion"], $entriesByPair);
                    return new Response(503, [], '{"message":"The outcome of creation is unknown"}');
                }
                self::assertSame('GET', $method);
                if (str_ends_with($uri, '/glossaries/remote') && $remoteId !== 'remote') {
                    return new Response(404);
                }
                $dictionaries = [];
                foreach ($entriesByPair as $pair => $entries) {
                    [$source, $target] = explode(':', $pair);
                    $dictionaries[$pair] = ['source_lang' => $source, 'target_lang' => $target, 'entry_count' => substr_count($entries, "\n") + 1];
                }
                if (str_contains($uri, '/entries?')) {
                    parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
                    $pair = $query['source_lang'] . ':' . $query['target_lang'];
                    $body = ['dictionaries' => [$dictionaries[$pair] + ['entries_format' => 'tsv', 'entries' => $entriesByPair[$pair]]]];
                } else {
                    $body = ['glossaries' => $remoteId === '' ? [] : [['glossary_id' => $remoteId, 'name' => $remoteName, 'dictionaries' => array_values($dictionaries)]]];
                }
                return new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR));
            });
            $store = new DeepLTerminologyStore($pool, $requests);
            GeneralUtility::getContainer()->set(DeepLTerminologyStore::class, $store);
        }
        $html = $this->backendAction([]);
        self::assertStringContainsString('Site glossary mode · AutoTranslate', $html);
        self::assertStringNotContainsString('value="import"', $html);
        self::assertStringNotContainsString('id="glossary-language"', $html);
        $html = $this->backendAction([], ['glossaryView' => 'effective']);
        self::assertTrue(str_contains($html, 'data-glossary-help="effective"'));
        self::assertMatchesRegularExpression('/<select id="glossary-language" name="targetLanguage"[^>]*data-global-event="change" data-action-submit="\$form"/', $html);
        self::assertStringContainsString('actions-refresh', $html);
        self::assertStringContainsString('actions-share-alt', $html);
        self::assertStringContainsString('typo3-copy-to-clipboard', $html);
        $html = $this->backendAction(['targetLanguage' => '2'], ['glossaryView' => 'effective']);
        self::assertStringContainsString('<option value="2" selected>French</option>', $html);
        self::assertStringContainsString('No published terms on this page for de-de → fr-fr.', $html);
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
            'uid' => 29, 'pid' => 2, 'title' => 'Global English', 'is_global' => 1,
            'source_language' => 'de-de', 'target_language' => 'en-gb',
        ]);
        (new TerminologyRepository($pool))->publish(29, [[
            'source_language' => 'de-de', 'target_language' => 'en-gb',
            'source_term' => 'Anmeldung', 'target_term' => 'Sign in',
        ]]);
        $html = $this->backendAction(['targetLanguage' => '1'], ['glossaryView' => 'effective']);
        self::assertStringContainsString('<th>Page ID</th>', $html);
        self::assertSame(1, preg_match(
            '/<td>Anmeldung<\/td><td>Sign in<\/td>\s*<td>\s*<a href="([^"]+)">29<\/a>\s*<\/td>\s*<td>\s*<a href="[^"]*id=2&amp;glossary=29[^"]*">2<\/a>/',
            $html,
            $links
        ));
        parse_str((string)parse_url(html_entity_decode($links[1]), PHP_URL_QUERY), $editQuery);
        self::assertSame([29 => 'edit'], $editQuery['edit'][TerminologyRepository::GLOSSARY]);
        parse_str((string)parse_url($editQuery['returnUrl'], PHP_URL_QUERY), $returnQuery);
        self::assertSame('1', $returnQuery['id']);
        self::assertSame('1', $returnQuery['targetLanguage']);
        self::assertSame('effective', $returnQuery['glossaryView']);
        self::assertStringContainsString('>Global</span>', $html);
        if ((new Typo3Version())->getMajorVersion() >= 12) {
            $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
                'uid' => 31, 'pid' => 1, 'title' => 'New terminology', 'source_language' => 'de-de', 'target_language' => 'en-gb',
            ]);
            $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
                'glossary' => 31, 'pid' => 1, 'source_term' => 'Kundenportal', 'target_term' => 'customer portal',
            ]);
            (new TerminologyRepository($pool))->publish(31, [[
                'source_language' => 'de-de', 'target_language' => 'en-gb',
                'source_term' => 'Kundenportal', 'target_term' => 'customer portal',
            ]]);
            $html = $this->backendAction(['target' => 31]);
            self::assertStringContainsString('New terminology (#31) · de-de → en-gb · DeepL synchronization pending', $html);
            $effective = new Terminology('DE', 'EN-GB', [
                ['source' => 'Anmeldung', 'target' => 'Sign in'],
                ['source' => 'Kundenportal', 'target' => 'customer portal'],
            ]);
            $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
                'fingerprint' => $store->fingerprint('example:fx', $effective), 'remote_id' => 'remote',
                'source_lang' => 'de', 'target_lang' => 'en',
            ]);
            $french = new Terminology('DE', 'FR', [['source' => 'Anmeldung', 'target' => 'Connexion']]);
            $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
                'fingerprint' => $store->fingerprint('example:fx', $french), 'remote_id' => 'remote',
                'source_lang' => 'de', 'target_lang' => 'fr',
            ]);
            $html = $this->backendAction([], ['glossaryView' => 'sync', 'glossary' => 31]);
            self::assertStringContainsString('The entries match.', $html);
            self::assertStringNotContainsString('value="publish"', $html);
            self::assertStringNotContainsString('value="deepl-sync"', $html);
            $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
                TerminologyRepository::ENTRY,
                ['target_term' => 'customer centre'],
                ['glossary' => 31]
            );
            $html = $this->backendAction(['target' => 31]);
            self::assertMatchesRegularExpression('/class="btn btn-warning" href="[^"]*glossaryView=sync[^"]*"/', $html);
            self::assertStringContainsString('data-identifier="actions-synchronize"', $html);
            self::assertStringNotContainsString('value="publish"', $html);
            $html = $this->backendAction([], ['glossaryView' => 'sync', 'glossary' => 31]);
            self::assertStringContainsString("Glossaries visible to this site's API key (1)", html_entity_decode($html, ENT_QUOTES));
            self::assertStringContainsString('The dictionaries differ.', $html);
            self::assertTrue(str_contains($html, 'data-glossary-help="dictionary"'));
            self::assertTrue(str_contains($html, 'data-glossary-help="sync"'));
            self::assertStringContainsString('Synchronize to DeepL and publish', $html);
            self::assertStringContainsString('Publish using a new DeepL glossary', $html);
            self::assertStringContainsString('name="confirmation"', $html);
            $html = $this->backendAction(['operation' => 'deepl-sync', 'target' => 31, 'confirmation' => 'invalid'], ['glossaryView' => 'sync', 'glossary' => 31]);
            self::assertStringContainsString('Review the DeepL comparison', $html);

            $pool->getConnectionForTable('tx_deepltranslate_glossary')->insert('tx_deepltranslate_glossary', [
                'pid' => 2, 'glossary_id' => 'remote', 'source_lang' => 'de', 'target_lang' => 'en',
            ]);
            $html = $this->backendAction([], ['glossaryView' => 'sync', 'glossary' => 31]);
            self::assertStringContainsString('This deletes the entire glossary linked to DeepL Translate (Glossary)', $html);
            self::assertStringContainsString('Replace WebVision glossary and publish', $html);
            self::assertStringContainsString('name="confirmation"', $html);

            $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
                'uid' => 32, 'pid' => 1, 'title' => 'French terminology', 'source_language' => 'en-gb', 'target_language' => 'fr-fr',
            ]);
            $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
                'glossary' => 32, 'pid' => 1, 'source_term' => 'customer portal', 'target_term' => 'portail client',
            ]);
            $html = $this->backendAction(['target' => 32], ['glossaryView' => 'sync', 'glossary' => 31]);
            self::assertStringContainsString('<option value="32" selected>French terminology (#32) · en-gb → fr-fr · Draft</option>', $html);
            self::assertStringNotContainsString('id="glossary-language"', $html);
            self::assertStringContainsString('The glossary uses en-gb → fr-fr.', $html);
            self::assertFalse(str_contains($html, '<p>French</p>'));

            $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
                TerminologyRepository::ENTRY,
                ['hidden' => 1],
                ['glossary' => 31]
            );
            $html = $this->backendAction([], ['glossaryView' => 'sync', 'glossary' => 31]);
            self::assertStringContainsString('de → en-gb · Terms (1) · Pages 1', $html);
            $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
                TerminologyRepository::ENTRY,
                ['hidden' => 0],
                ['glossary' => 31]
            );
            $html = $this->backendAction([], ['glossaryView' => 'sync', 'glossary' => 31]);
            self::assertSame([], $writes);
            self::assertSame(1, preg_match('/name="confirmation" value="([a-f0-9]{64})"/', $html, $confirmation));
            $html = $this->backendAction(['operation' => 'deepl-sync', 'target' => 31, 'confirmation' => $confirmation[1]], ['glossaryView' => 'sync', 'glossary' => 31]);
            self::assertStringContainsString('Resume DeepL replacement', $html);
            self::assertStringContainsString('Restore original DeepL glossary', $html);
            self::assertSame(['DELETE', 'POST'], $writes);
            $html = $this->backendAction(['operation' => 'deepl-resume-replacement', 'target' => 31], ['glossaryView' => 'sync', 'glossary' => 31]);
            self::assertStringContainsString('The replacement DeepL glossary is linked and the AutoTranslate glossary is published.', $html);
            self::assertStringNotContainsString('Resume DeepL replacement', $html);
            self::assertStringNotContainsString('id="term-source"', $html);
            self::assertStringContainsString('id="deepl-remote"', $html);
            self::assertMatchesRegularExpression('/<option value="replacement" +selected>/', $html);
            self::assertStringContainsString('The entries match.', $html);
            self::assertSame('31', $this->menuLinks($html, 'sync')['sync']['glossary']);
            self::assertSame(['DELETE', 'POST'], $writes);
            $published = (new TerminologyRepository($pool))->find(31)['published_terms'];
            self::assertStringContainsString('customer centre', $published);
            self::assertSame('', $store->boundId('example:fx', $effective));
            self::assertSame('replacement', $store->boundId('example:fx', $french));
            self::assertSame('replacement', $store->boundId('example:fx', new Terminology('DE', 'EN-GB', [
                ['source' => 'Anmeldung', 'target' => 'Sign in'],
                ['source' => 'Kundenportal', 'target' => 'customer centre'],
            ])));
        }
    }

    public function testBackendEditsOnlySelectedDraftAndRejectsStaleOrForeignEntries(): void
    {
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable('pages')->insert('pages', ['uid' => 1, 'pid' => 0, 'title' => 'Storage', 'doktype' => 254]);
        $pool->getConnectionForTable('be_users')->insert('be_users', ['uid' => 1, 'username' => 'admin', 'admin' => 1]);
        $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($GLOBALS['BE_USER']);
        foreach ([30, 31] as $id) {
            $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
                'uid' => $id, 'pid' => 1, 'title' => 'Support ' . $id, 'source_language' => 'en', 'target_language' => 'fr',
            ]);
        }
        $repository = new TerminologyRepository($pool);
        $html = $this->backendAction(['target' => '31']);
        self::assertSame(1, substr_count($html, 'data-glossary-help="publish"'));
        self::assertTrue(str_contains($html, 'aria-label="Glossary and publication"'));
        self::assertTrue(str_contains($html, 'title="The glossary source language must match the site’s default language.'));
        self::assertTrue(str_contains($html, 'data-identifier="actions-info-circle"'));
        self::assertMatchesRegularExpression('/<select id="glossary-publish" name="target"[^>]*data-global-event="change" data-action-submit="\$form"/', $html);
        self::assertTrue(str_contains($html, '<option value="31" selected>Support 31'));
        self::assertMatchesRegularExpression(
            '/id="glossary-publish"[^>]*>.*?<\/select>(?:(?!<\/form>).)*?aria-label="Edit glossary settings">\s*<span[^>]+data-identifier="actions-open"/s',
            $html
        );
        self::assertTrue(str_contains($html, 'name="entry" value="0"'));
        self::assertSame(1, substr_count($html, 'id="term-editor"'));
        $row = $this->termRow($html, 'new');
        self::assertStringContainsString('form="term-editor" name="source_term"', $row);
        self::assertStringContainsString('form="term-editor" name="target_term"', $row);
        self::assertStringContainsString('Add term', $row);
        $insert = [
            'operation' => 'term-save', 'entry' => '0', 'target' => 31, 'revision' => $this->revision($html),
            'source_term' => ' Service ', 'target_term' => ' Assistance ',
        ];
        $html = $this->backendAction($insert);
        $entries = $repository->entries(31);
        self::assertCount(1, $entries);
        self::assertSame([], $repository->entries(30));
        self::assertSame('Service', $entries[0]['source_term']);
        self::assertSame('Assistance', $entries[0]['target_term']);
        self::assertSame('', $entries[0]['source_language']);
        self::assertEmpty($repository->find(31)['published_terms']);
        $duplicate = $this->backendAction(['revision' => $this->revision($html)] + $insert);
        self::assertTrue(str_contains($duplicate, 'This source term is already active.'));
        self::assertCount(1, $repository->entries(31));
        $entryId = (int)$entries[0]['uid'];
        $repository->publish(31, [[
            'source_language' => 'en', 'target_language' => 'fr', 'source_term' => 'Service', 'target_term' => 'Assistance',
        ]]);
        $published = $repository->find(31)['published_terms'];
        $displayRow = $this->termRow($html, (string)$entryId);
        self::assertMatchesRegularExpression('/name="editEntry"[^>]+aria-label="Edit"[^>]*>\s*<span[^>]+data-identifier="actions-open"/', $displayRow);
        self::assertMatchesRegularExpression('/name="removeEntry"[^>]+aria-label="Remove"[^>]*>\s*<span[^>]+data-identifier="actions-edit-delete"/', $displayRow);
        self::assertStringContainsString('id="term-hidden-' . $entryId . '"', $displayRow);
        self::assertStringContainsString('name="operation" value="term-visibility"', $displayRow);

        $html = $this->backendAction(['operation' => 'term-select', 'target' => 31, 'editEntry' => $entryId]);
        self::assertStringContainsString('<option value="31" selected>Support 31 (#31) · en → fr · Published</option>', $html);
        $editRow = $this->termRow($html, (string)$entryId);
        self::assertStringContainsString('form="term-editor" name="target_term"', $editRow);
        self::assertStringContainsString('value="Assistance" placeholder=', $editRow);
        self::assertStringContainsString('id="term-hidden" class="form-check-input" type="checkbox" role="switch"', $editRow);
        self::assertStringContainsString('Save changes', $editRow);
        self::assertStringContainsString('Cancel', $editRow);
        self::assertStringNotContainsString('id="term-row-new"', $html);
        self::assertStringContainsString('data-glossary-help="hidden"', $html);
        $toggle = ['operation' => 'term-visibility', 'target' => '31', 'entry' => (string)$entryId];
        $html = $this->backendAction($toggle + ['revision' => $this->revision($html), 'hidden' => '1', 'source_term' => 'Ignored']);
        self::assertSame([], $repository->entries(31));
        self::assertSame('Service', $repository->entries(31, true)[0]['source_term']);
        self::assertTrue(str_contains($html, 'name="hidden" value="1" checked'));
        self::assertSame($published, $repository->find(31)['published_terms']);
        $html = $this->backendAction($toggle + ['revision' => $this->revision($html)]);
        self::assertSame('Assistance', $repository->entries(31)[0]['target_term']);
        self::assertSame($published, $repository->find(31)['published_terms']);
        $edit = ['entry' => $entryId, 'revision' => $this->revision($html), 'target_term' => 'Aide', 'hidden' => 1] + $insert;
        $html = $this->backendAction($edit);
        self::assertSame([], $repository->entries(31));
        self::assertSame('Aide', $repository->entries(31, true)[0]['target_term']);
        self::assertStringContainsString('<option value="31" selected>Support 31 (#31) · en → fr · Unpublished changes</option>', $html);
        $stale = $this->backendAction(['target_term' => 'Stale'] + $edit);
        self::assertTrue(str_contains($stale, 'The glossary changed.'));
        self::assertStringContainsString('value="Stale"', $this->termRow($stale, (string)$entryId));
        self::assertSame('Aide', $repository->entries(31, true)[0]['target_term']);
        $html = $this->backendAction(['target' => '30']);
        self::assertTrue(str_contains($html, '<option value="30" selected>Support 30'));
        self::assertTrue(str_contains($html, 'This glossary has no terms yet.'));
        self::assertFalse(str_contains($html, 'Aide'));
        $delete = ['operation' => 'term-delete', 'entry' => $entryId];
        $this->backendAction($delete + ['target' => 30, 'revision' => $this->revision($html)]);
        self::assertCount(1, $repository->entries(31, true));
        $html = $this->backendAction(['operation' => 'term-select', 'target' => 31, 'removeEntry' => $entryId]);
        self::assertStringContainsString('Remove this term from the draft?', $this->termRow($html, (string)$entryId));
        self::assertStringContainsString('name="operation" value="term-delete"', $html);
        $this->backendAction($delete + ['target' => 31, 'revision' => $this->revision($html)]);
        self::assertSame([], $repository->entries(31, true));
        self::assertSame($published, $repository->find(31)['published_terms']);
    }

    public function testEditorRightsSeparatePublishingAndDeepLSynchronization(): void
    {
        $this->createEditorFixture();
        $pool = $this->getConnectionPool();
        $terms = new Terminology('DE', 'EN-GB', [['source' => 'Begriff', 'target' => 'Published']]);
        $methods = [];
        $entries = "Begriff\tDrift";
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ) use (&$methods, &$entries): Response {
            $methods[] = $method;
            if ($method === 'POST') {
                self::assertStringEndsWith('/v3/glossaries', $uri);
                self::assertSame("Begriff\tReleased by publisher", $options['json']['dictionaries'][0]['entries']);
                return new Response(201, [], json_encode([
                    'glossary_id' => 'created-by-publisher', 'name' => $options['json']['name'],
                    'dictionaries' => [['source_lang' => 'de', 'target_lang' => 'en', 'entry_count' => 1]],
                ], JSON_THROW_ON_ERROR));
            }
            if (str_ends_with($uri, '/v3/glossaries') && $entries === "Begriff\tUnpublished draft") {
                return new Response(200, [], '{"glossaries":[]}');
            }
            if ($method === 'PUT') {
                self::assertStringEndsWith('/glossaries/linked/dictionaries', $uri);
                $entries = $options['json']['entries'];
                return new Response(200, [], '{"source_lang":"de","target_lang":"en","entry_count":1}');
            }
            if (str_contains($uri, '/entries?')) {
                self::assertStringContainsString('/glossaries/linked/entries?', $uri);
                return new Response(200, [], json_encode(['dictionaries' => [[
                    'source_lang' => 'de', 'target_lang' => 'en', 'entries_format' => 'tsv', 'entries' => $entries,
                ]]], JSON_THROW_ON_ERROR));
            }
            self::assertStringEndsWith('/glossaries/linked', $uri);
            return new Response(200, [], '{"glossary_id":"linked","name":"AutoTranslate test","dictionaries":[{"source_lang":"de","target_lang":"en","entry_count":1}]}');
        });
        $store = new DeepLTerminologyStore($pool, $requests);
        GeneralUtility::getContainer()->set(DeepLTerminologyStore::class, $store);
        $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
            'fingerprint' => $store->fingerprint('example:fx', $terms), 'remote_id' => 'linked',
            'source_lang' => 'de', 'target_lang' => 'en',
        ]);
        $query = ['glossaryView' => 'sync', 'glossary' => 10];
        $repository = new TerminologyRepository($pool);
        $published = $repository->find(10)['published_terms'];

        $this->selectEditor(2);
        $html = $this->backendAction([], ['glossaryView' => 'effective']);
        self::assertStringContainsString('id="glossary-language"', $html);
        self::assertStringContainsString('<td>Published</td>', $html);
        self::assertStringContainsString('Some effective terms are hidden', $html);
        self::assertStringNotContainsString('Private inherited term', $html);
        self::assertStringNotContainsString('id="glossary-language"', $this->backendAction([], ['id' => 2, 'glossaryView' => 'effective']));
        self::assertStringNotContainsString('value="publish"', $this->backendAction(['operation' => 'publish', 'target' => 10], $query));
        self::assertSame($published, $repository->find(10)['published_terms']);
        self::assertSame([], $methods);

        // A shared glossary outside the mount must be filtered. Remove it before testing delegated publication.
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->update(TerminologyRepository::GLOSSARY, ['hidden' => 1], ['uid' => 20]);

        $this->selectEditor(3);
        $html = $this->backendAction([], $query);
        self::assertStringContainsString('value="publish"', $html);
        self::assertStringNotContainsString('id="deepl-combination"', $html);
        $this->backendAction(['operation' => 'deepl-sync', 'target' => 10, 'confirmation' => 'invalid'], $query);
        self::assertSame([], $methods);

        $this->selectEditor(4);
        $html = $this->backendAction([], $query);
        self::assertStringContainsString('Synchronize published terms to DeepL', $html);
        self::assertStringNotContainsString('id="deepl-remote"', $html);
        self::assertStringNotContainsString('Glossaries visible to this site', $html);
        self::assertStringNotContainsString('Unpublished draft', $html);
        self::assertStringNotContainsString('value="publish"', $html);
        self::assertSame(1, preg_match('/name="confirmation" value="([a-f0-9]{64})"/', $html, $confirmation));
        foreach (['publish', 'deepl-resume-replacement', 'deepl-restore-replacement'] as $operation) {
            $this->backendAction(['operation' => $operation, 'target' => 10], $query);
            self::assertNotContains('PUT', $methods);
            self::assertNotContains('DELETE', $methods);
        }
        // Rendering a blocked POST may refresh the comparison token, so submit the latest one.
        $html = $this->backendAction([], $query);
        self::assertSame(1, preg_match('/name="confirmation" value="([a-f0-9]{64})"/', $html, $confirmation));
        $html = $this->backendAction(['operation' => 'deepl-sync', 'target' => 10, 'confirmation' => $confirmation[1]], $query);
        self::assertStringContainsString('The published AutoTranslate terms were synchronized to DeepL.', $html);
        self::assertStringContainsString('The entries match.', $html);
        self::assertStringNotContainsString('name="confirmation"', $html);
        self::assertSame('10', $this->menuLinks($html, 'sync')['sync']['glossary']);
        self::assertSame("Begriff\tPublished", $entries);
        self::assertSame($published, $repository->find(10)['published_terms']);

        $this->selectEditor(5);
        $html = $this->backendAction([], $query);
        self::assertStringContainsString('Synchronize to DeepL and publish', $html);
        self::assertSame(1, preg_match('/name="confirmation" value="([a-f0-9]{64})"/', $html, $confirmation));
        $html = $this->backendAction(['operation' => 'deepl-sync', 'target' => 10, 'confirmation' => $confirmation[1]], $query);
        self::assertStringContainsString('The DeepL dictionary is synchronized', $html);
        self::assertStringContainsString('The entries match.', $html);
        self::assertStringNotContainsString('name="confirmation"', $html);
        self::assertSame('10', $this->menuLinks($html, 'sync')['sync']['glossary']);
        self::assertSame("Begriff\tUnpublished draft", $entries);
        self::assertStringContainsString('Unpublished draft', $repository->find(10)['published_terms']);

        // A second site that uses the same published dictionary prevents delegated changes.
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->update(
            TerminologyRepository::GLOSSARY, ['hidden' => 0, 'is_global' => 0], ['uid' => 20]
        );
        $repository->publish(20, json_decode($repository->find(10)['published_terms'], true, 512, JSON_THROW_ON_ERROR));
        $before = $methods;
        self::assertStringContainsString('No linked DeepL dictionary is available', $this->backendAction([], $query));
        self::assertSame($before, $methods);
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->update(TerminologyRepository::GLOSSARY, ['hidden' => 1], ['uid' => 20]);

        // A direct site selection also puts the dictionary outside this editor's publication scope.
        $sites = GeneralUtility::makeInstance(SiteFinder::class);
        $original = $sites->getSiteByIdentifier('site-2')->getConfiguration();
        $secondSite = $original;
        $secondSite['languages'][1][DeepLTerminologyStore::SITE_LANGUAGE_FIELD] = 'linked';
        $writer = GeneralUtility::makeInstance(class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class);
        $writer->write('site-2', $secondSite);
        $sites->getAllSites(false);
        $html = $this->backendAction([], $query);
        self::assertStringContainsString('No linked DeepL dictionary is available', $html);
        self::assertStringNotContainsString('name="confirmation"', $html);
        self::assertSame($before, $methods);
        $writer->write('site-2', $original);
        $sites->getAllSites(false);

        // A remote ID linked to WebVision is excluded even when both group rights are granted.
        $pool->getConnectionForTable('tx_deepltranslate_glossary')->insert('tx_deepltranslate_glossary', [
            'pid' => 2, 'glossary_id' => 'linked', 'source_lang' => 'de', 'target_lang' => 'en',
        ]);
        $before = $methods;
        $html = $this->backendAction([], $query);
        self::assertStringContainsString('No linked DeepL dictionary is available', $html);
        self::assertStringNotContainsString('name="confirmation"', $html);
        self::assertSame($before, $methods);

        $this->selectEditor(3);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(
            TerminologyRepository::ENTRY, ['target_term' => 'Released by publisher'], ['glossary' => 10]
        );
        $before = count($methods);
        $html = $this->backendAction(['operation' => 'publish', 'target' => 10], $query);
        self::assertStringContainsString('Glossary published.', $html);
        self::assertStringContainsString('Released by publisher', $repository->find(10)['published_terms']);
        self::assertSame(['GET', 'POST'], array_slice($methods, $before));
    }

    public function testEditorCannotPublishGlossaryAffectingAnotherSite(): void
    {
        $this->createEditorFixture();
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->update(TerminologyRepository::GLOSSARY, ['is_global' => 1], ['uid' => 10]);
        $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->update(TerminologyRepository::GLOSSARY, ['hidden' => 1], ['uid' => 20]);
        $this->writeEditorSite(2, '10');
        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::never())->method('request');
        GeneralUtility::getContainer()->set(DeepLTerminologyStore::class, new DeepLTerminologyStore($pool, $requests));
        $repository = new TerminologyRepository($pool);
        $published = $repository->find(10)['published_terms'];
        $this->selectEditor(3);
        $query = ['glossaryView' => 'sync', 'glossary' => 10];
        self::assertStringNotContainsString('value="publish"', $this->backendAction([], $query));
        $html = $this->backendAction(['operation' => 'publish', 'target' => 10], $query);
        self::assertStringContainsString('The glossary operation could not be completed.', $html);
        self::assertSame($published, $repository->find(10)['published_terms']);
    }

    public function testPublishedGlossaryCannotBeHiddenOrDeletedOutsidePublicationScope(): void
    {
        $this->createEditorFixture();
        $pool = $this->getConnectionPool();
        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->update($table, ['is_global' => 1], ['uid' => 10]);
        $this->writeEditorSite(2, '10');
        $service = GeneralUtility::makeInstance(ManagedGlossaryService::class);
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId(2);
        $terms = $service->effectiveTerms($site, 2, 1, 'DE', 'EN-GB');
        self::assertSame(['Published'], array_column($terms, 'target'));

        foreach ([4, 3] as $userId) {
            $this->selectEditor($userId);
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            $handler->start([$table => [10 => ['hidden' => 1]]], []);
            $handler->process_datamap();
            self::assertStringContainsString('Changing a published glossary requires publication rights', implode(' ', $handler->errorLog));

            foreach (['delete' => 1, 'move' => 2] as $command => $value) {
                $handler = GeneralUtility::makeInstance(DataHandler::class);
                $handler->start([], [$table => [10 => [$command => $value]]]);
                $handler->process_cmdmap();
                self::assertStringContainsString('Changing a published glossary requires publication rights', implode(' ', $handler->errorLog));
            }
            $glossary = (new TerminologyRepository($pool))->find(10);
            self::assertSame(0, (int)$glossary['hidden']);
            self::assertSame(0, (int)$glossary['deleted']);
            self::assertSame(1, (int)$glossary['pid']);
            self::assertSame($terms, $service->effectiveTerms($site, 2, 1, 'DE', 'EN-GB'));
        }

        $pool->getConnectionForTable($table)->update($table, ['deleted' => 1], ['uid' => 10]);
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], [$table => [10 => ['undelete' => 1]]]);
        $handler->process_cmdmap();
        self::assertStringContainsString('Changing a published glossary requires publication rights', implode(' ', $handler->errorLog));
        self::assertNull((new TerminologyRepository($pool))->find(10));
    }

    public function testDeletingGlossaryStorageRequiresPublicationScope(): void
    {
        $this->createEditorFixture();
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable('pages')->insert('pages', [
            'uid' => 3, 'pid' => 1, 'title' => 'Glossaries', 'doktype' => 254, 'perms_everybody' => 31,
        ]);
        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->update($table, ['pid' => 3, 'is_global' => 1], ['uid' => 10]);
        $pool->getConnectionForTable(TerminologyRepository::ENTRY)->update(TerminologyRepository::ENTRY, ['pid' => 3], ['glossary' => 10]);
        $this->writeEditorSite(2, '10');
        $repository = new TerminologyRepository($pool);

        foreach ([4 => 'requires publication rights', 3 => 'outside your publication scope'] as $userId => $message) {
            $pool->getConnectionForTable('be_groups')->update('be_groups', [
                'tables_modify' => 'pages,' . $table . ',' . TerminologyRepository::ENTRY,
            ], ['uid' => $userId]);
            $this->selectEditor($userId);
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            $handler->start([], ['pages' => [3 => ['delete' => 1]]]);
            $handler->process_cmdmap();

            self::assertStringContainsString($message, implode(' ', $handler->errorLog));
            self::assertNotNull(Records::getRecord('pages', 3));
            self::assertNotNull($repository->find(10));
        }
    }

    public function testGlossaryEditorMayChangeDraftVisibilityAndPublisherMayChangePublishedVisibilityWithinScope(): void
    {
        $this->createEditorFixture();
        $pool = $this->getConnectionPool();
        $requests = $this->createMock(RequestFactory::class);
        $requests->method('request')->willReturnCallback(static function (string $uri, string $method): Response {
            self::assertSame('GET', $method);
            $id = str_contains($uri, '/glossaries/inherited') ? 'inherited' : 'combined';
            $dictionary = ['source_lang' => 'de', 'target_lang' => 'en'];
            if (str_contains($uri, '/entries?')) {
                $entries = $id === 'combined' ? "Begriff\tPublished\n" : '';
                $dictionary += ['entries_format' => 'tsv', 'entries' => $entries . "Private inherited term\tPublished"];
            }
            return new Response(200, [], json_encode(['glossary_id' => $id, 'name' => $id, 'dictionaries' => [$dictionary]], JSON_THROW_ON_ERROR));
        });
        $store = new DeepLTerminologyStore($pool, $requests);
        GeneralUtility::getContainer()->set(DeepLTerminologyStore::class, $store);
        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->insert($table, ['uid' => 11, 'pid' => 1, 'title' => 'Draft']);
        $this->selectEditor(4);
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([$table => [11 => ['hidden' => 1]]], []);
        $handler->process_datamap();
        self::assertSame([], $handler->errorLog);
        self::assertNull((new TerminologyRepository($pool))->find(11));

        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], [$table => [10 => ['copy' => 1]]]);
        $handler->process_cmdmap();
        $newId = (int)($handler->copyMappingArray_merged[$table][10] ?? 0);
        self::assertGreaterThan(0, $newId);
        $copy = (new TerminologyRepository($pool))->find($newId);
        self::assertNotNull($copy);
        self::assertEmpty($copy['published_terms']);

        $combined = GeneralUtility::makeInstance(ManagedGlossaryService::class)->effectiveTerminology(1, 1, 'DE', 'EN-GB');
        $inherited = new Terminology('DE', 'EN-GB', [['source' => 'Private inherited term', 'target' => 'Published']]);
        foreach (['combined' => $combined, 'inherited' => $inherited] as $remoteId => $terms) {
            $pool->getConnectionForTable('tx_autotranslate_glossary_resource')->insert('tx_autotranslate_glossary_resource', [
                'fingerprint' => $store->fingerprint('example:fx', $terms), 'remote_id' => $remoteId,
                'source_lang' => 'de', 'target_lang' => 'en',
            ]);
        }

        $this->selectEditor(3);
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([$table => [10 => ['hidden' => 1]]], []);
        $handler->process_datamap();
        self::assertSame([], $handler->errorLog);
        self::assertNull((new TerminologyRepository($pool))->find(10));

        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([$table => [10 => ['hidden' => 0]]], []);
        $handler->process_datamap();
        self::assertSame([], $handler->errorLog);
        self::assertNotNull((new TerminologyRepository($pool))->find(10));
    }

    public function testGlossaryPublicationChecksInheritedReadOnlyPagesAndStopsAtNestedSites(): void
    {
        $this->createEditorFixture();
        $pool = $this->getConnectionPool();
        $table = TerminologyRepository::GLOSSARY;
        $pool->getConnectionForTable($table)->update($table, ['hidden' => 1], ['uid' => 20]);
        $pool->getConnectionForTable('pages')->insert('pages', [
            'uid' => 3, 'pid' => 1, 'title' => 'Editable', 'doktype' => 1, 'perms_everybody' => 31,
        ]);
        $pool->getConnectionForTable('pages')->insert('pages', [
            'uid' => 4, 'pid' => 3, 'title' => 'Read-only', 'doktype' => 1, 'perms_everybody' => 1, 'hidden' => 1,
        ]);
        $pool->getConnectionForTable('pages')->update('pages', ['pid' => 1, 'perms_everybody' => 1], ['uid' => 2]);

        $requests = $this->createMock(RequestFactory::class);
        $requests->expects(self::exactly(2))->method('request')->willReturnCallback(static function (
            string $uri, string $method, array $options
        ): Response {
            if ($method === 'POST') {
                return new Response(201, [], json_encode([
                    'glossary_id' => 'published', 'name' => $options['json']['name'],
                    'dictionaries' => [['source_lang' => 'de', 'target_lang' => 'en', 'entry_count' => 1]],
                ], JSON_THROW_ON_ERROR));
            }
            return new Response(200, [], '{"glossaries":[]}');
        });
        GeneralUtility::getContainer()->set(DeepLTerminologyStore::class, new DeepLTerminologyStore($pool, $requests));
        $this->selectEditor(3);
        $query = ['glossaryView' => 'sync', 'glossary' => 10];
        $publish = ['operation' => 'publish', 'target' => 10];
        $repository = new TerminologyRepository($pool);
        $previous = $repository->find(10)['published_terms'];
        self::assertFalse(GlossaryPermissions::canWritePage($GLOBALS['BE_USER'], 4));
        self::assertStringNotContainsString('value="publish"', $this->backendAction([], $query));
        self::assertStringContainsString('The glossary operation could not be completed.', $this->backendAction($publish, $query));
        self::assertSame($previous, $repository->find(10)['published_terms']);

        $pool->getConnectionForTable('pages')->update('pages', ['perms_everybody' => 31], ['uid' => 4]);
        self::assertFalse(GlossaryPermissions::canWritePage($GLOBALS['BE_USER'], 2));
        self::assertStringContainsString('Glossary published.', $this->backendAction($publish, $query));
        self::assertStringContainsString('Unpublished draft', $repository->find(10)['published_terms']);
    }

    private function createEditorFixture(): void
    {
        $pool = $this->getConnectionPool();
        foreach ([1, 2] as $pageId) {
            $pool->getConnectionForTable('pages')->insert('pages', [
                'uid' => $pageId, 'pid' => 0, 'is_siteroot' => 1, 'title' => 'Site ' . $pageId,
                'doktype' => 1, 'perms_everybody' => 31,
            ]);
        }
        $this->writeEditorSite(1, '20');
        $this->writeEditorSite(2, '');
        foreach ([10 => 1, 20 => 2] as $uid => $pid) {
            $pool->getConnectionForTable(TerminologyRepository::GLOSSARY)->insert(TerminologyRepository::GLOSSARY, [
                'uid' => $uid, 'pid' => $pid, 'title' => 'Glossary ' . $uid, 'is_global' => (int)($uid === 20),
                'source_language' => 'de', 'target_language' => 'en',
            ]);
            $entry = ['source_term' => $uid === 10 ? 'Begriff' : 'Private inherited term', 'target_term' => 'Published'];
            $pool->getConnectionForTable(TerminologyRepository::ENTRY)->insert(TerminologyRepository::ENTRY, [
                'glossary' => $uid, 'pid' => $pid, 'target_term' => 'Unpublished draft',
            ] + $entry);
            (new TerminologyRepository($pool))->publish($uid, [['source_language' => 'de', 'target_language' => 'en'] + $entry]);
        }
        $tables = TerminologyRepository::GLOSSARY . ',' . TerminologyRepository::ENTRY;
        $options = [
            2 => '',
            3 => 'autotranslateGlossary:publish',
            4 => 'autotranslateGlossary:synchronize',
            5 => 'autotranslateGlossary:publish,autotranslateGlossary:synchronize',
        ];
        foreach ($options as $uid => $customOptions) {
            $pool->getConnectionForTable('be_groups')->insert('be_groups', [
                'uid' => $uid, 'title' => 'Editors ' . $uid,
                'groupMods' => 'web_AutotranslateGlossary,web_autotranslate_glossary', 'db_mountpoints' => '1',
                'tables_select' => $tables, 'tables_modify' => $uid === 2 ? '' : $tables,
                'custom_options' => $customOptions, 'allowed_languages' => '0,1',
            ]);
            $pool->getConnectionForTable('be_users')->insert('be_users', [
                'uid' => $uid, 'username' => 'editor' . $uid, 'usergroup' => (string)$uid, 'options' => 1,
            ]);
        }
    }

    private function writeEditorSite(int $pageId, string $globalGlossaries): void
    {
        $siteWriter = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($siteWriter)->write('site-' . $pageId, [
            'rootPageId' => $pageId, 'base' => 'https://site-' . $pageId . '.example.test/', 'deeplAuthKey' => 'example:fx',
            'autotranslateGlossaryMode' => 'autotranslate', 'autotranslateGlobalGlossaries' => $globalGlossaries,
            'languages' => [
                ['title' => 'German', 'languageId' => 0, 'enabled' => true, 'base' => '/', 'locale' => 'de_DE.UTF-8', 'deeplSourceLang' => 'DE'],
                ['title' => 'English', 'languageId' => 1, 'enabled' => true, 'base' => '/en/', 'locale' => 'en_GB.UTF-8', 'deeplTargetLang' => 'EN-GB'],
            ],
        ]);
    }

    private function selectEditor(int $uid): void
    {
        $this->setUpBackendUser($uid);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($GLOBALS['BE_USER']);
    }

    private function termRow(string $html, string $id): string
    {
        self::assertSame(1, preg_match('/<tbody>.*?(<tr[^>]*id="term-row-' . preg_quote($id, '/') . '"[^>]*>.*?<\/tr>)/s', $html, $matches));
        return $matches[1];
    }

    private function revision(string $html): string
    {
        self::assertSame(1, preg_match('/name="revision" value="([a-f0-9]{64})"/', $html, $matches));
        return $matches[1];
    }

    private function backendAction(array $body, array $query = []): string
    {
        $legacy = (new Typo3Version())->getMajorVersion() < 12;
        $path = $legacy ? '/module/web/AutotranslateGlossary' : '/module/autotranslate/glossary';
        $route = GeneralUtility::makeInstance(Router::class)->match($path);
        if ($legacy) {
            $route->setOption('moduleConfiguration', $GLOBALS['TBE_MODULES']['_configuration']['web_AutotranslateGlossary']);
        }
        $query += ['id' => 1];
        $request = new ServerRequest('https://example.test/typo3' . $path . '?' . http_build_query($query), $body === [] ? 'GET' : 'POST');
        $request = $request
            ->withQueryParams($query)
            ->withParsedBody($body)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', $route)
            ->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        if (!$legacy) {
            $module = GeneralUtility::makeInstance(ModuleProvider::class)->getModule('web_autotranslate_glossary');
            self::assertNotNull($module);
            $request = $request->withAttribute('module', $module)
                ->withAttribute('moduleData', ModuleData::createFromModule($module, []));
        }
        // TYPO3 11 and 12 append each response to the same PageRenderer in this test process.
        if ((new Typo3Version())->getMajorVersion() < 13) {
            GeneralUtility::makeInstance(PageRenderer::class)->setBodyContent('');
        }
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $response = GeneralUtility::makeInstance(Bootstrap::class)->handleBackendRequest($request);
        self::assertSame(200, $response->getStatusCode());
        return (string)$response->getBody();
    }
}
