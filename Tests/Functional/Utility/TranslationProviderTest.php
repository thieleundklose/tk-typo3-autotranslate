<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Tests\Functional\Utility;

use DeepL\TextResult;
use Symfony\Component\DependencyInjection\Container;
use ThieleUndKlose\Autotranslate\Controller\BatchTranslationBaseController;
use ThieleUndKlose\Autotranslate\Domain\Model\BatchItem;
use ThieleUndKlose\Autotranslate\Service\BatchTranslationService;
use ThieleUndKlose\Autotranslate\Service\FileMetadataTranslationService;
use ThieleUndKlose\Autotranslate\Service\TranslationCacheService;
use ThieleUndKlose\Autotranslate\Translation\TranslatedText;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;
use ThieleUndKlose\Autotranslate\UserFunction\FormEngine\AutotranslateLanguagesItems;
use ThieleUndKlose\Autotranslate\Utility\DeeplApiHelper;
use ThieleUndKlose\Autotranslate\Utility\Records;
use ThieleUndKlose\Autotranslate\Utility\Translator;
use TYPO3\CMS\Backend\Configuration\SiteTcaConfiguration;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\DataHandling\ReferenceIndexUpdater;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\RootlineUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class TranslationProviderTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'frontend'];
    protected array $testExtensionsToLoad = ['thieleundklose/autotranslate'];
    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => ['autotranslate' => ['additionalTables' => 'sys_category']],
        'SYS' => ['caching' => ['cacheConfigurations' => [
            'rootline' => ['backend' => TransientMemoryBackend::class],
        ]]],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $container = GeneralUtility::getContainer();
        self::assertInstanceOf(Container::class, $container);
        $container->set(DemoTranslationProvider::class, new DemoTranslationProvider());
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass'] = DemoTranslationProvider::class;
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['apiKey'] = '';
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['caching'] = '1';
    }

    public function testSavingRootCategoryUsesTheOnlySite(): void
    {
        $this->setUpRootCategoryForTranslation();

        self::assertSame([['German', 1]], $this->getCategoryLanguageItems(0));
        self::assertSame([], $this->getCategoryLanguageItems(-999));

        $translation = $this->saveRootCategoryAndFindTranslation();
        self::assertIsArray($translation);
        self::assertSame(0, (int)$translation['pid']);
        self::assertSame('Hallo', $translation['title']);
    }

    public function testSavingRootCategorySkipsTranslationWithSeveralSites(): void
    {
        $this->setUpRootCategoryForTranslation();
        $this->getConnectionPool()->getConnectionForTable('pages')->insert('pages', [
            'uid' => 3,
            'pid' => 0,
            'title' => 'Second root',
        ]);
        $siteWriter = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($siteWriter)->write('second-site', [
            'rootPageId' => 3,
            'base' => 'https://other.example.test/',
            'languages' => [['title' => 'English', 'enabled' => true, 'languageId' => 0, 'base' => '/', 'locale' => 'en_US.UTF-8']],
        ]);

        self::assertSame([], $this->getCategoryLanguageItems(0));
        self::assertNull($this->saveRootCategoryAndFindTranslation());
    }

    private function setUpRootCategoryForTranslation(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('sys_category');
        $table = $connection->createSchemaManager()->introspectTable('sys_category');
        $columns = [
            'autotranslate_languages' => 'VARCHAR(255) DEFAULT NULL',
            'autotranslate_exclude' => 'SMALLINT DEFAULT 0 NOT NULL',
            'autotranslate_last' => 'INT DEFAULT 0 NOT NULL',
        ];
        // Fill in translation fields that this TYPO3 version does not generate from TCA.
        foreach ($columns as $column => $definition) {
            if (!$table->hasColumn($column)) {
                $connection->executeStatement('ALTER TABLE sys_category ADD ' . $column . ' ' . $definition);
            }
        }

        $this->setUpContentForTranslation([
            'autotranslateSysCategoryEnabled' => true,
            'autotranslateSysCategoryTextfields' => 'title',
        ]);
    }

    private function getCategoryLanguageItems(int $pid): array
    {
        $configuration = [
            'table' => 'sys_category',
            'row' => ['pid' => $pid, 'sys_language_uid' => 0],
            'items' => [],
        ];
        $parent = null;
        GeneralUtility::makeInstance(AutotranslateLanguagesItems::class)->itemsProcFunc($configuration, $parent);

        return $configuration['items'];
    }

    private function saveRootCategoryAndFindTranslation(): ?array
    {
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start(['sys_category' => ['NEWcategory' => [
            'pid' => 0,
            'title' => 'Welcome',
            'sys_language_uid' => 0,
            'autotranslate_languages' => '1',
        ]]], []);
        $handler->process_datamap();

        self::assertSame([], $handler->errorLog);
        self::assertArrayHasKey('NEWcategory', $handler->substNEWwithIDs);

        return Records::getRecordTranslation('sys_category', (int)$handler->substNEWwithIDs['NEWcategory'], 1);
    }

    public function testConfiguredProviderPopulatesSiteLanguagesWithoutADeepLKey(): void
    {
        $columns = (new SiteTcaConfiguration())->getTca()['site_language']['columns'];
        $sourceConfig = $columns['deeplSourceLang']['config'];
        $targetConfig = $columns['deeplTargetLang']['config'];

        self::assertSame(['Please Choose', 'English'], array_column($sourceConfig['items'], 'label'));
        self::assertSame(['', 'EN'], array_column($sourceConfig['items'], 'value'));
        self::assertSame(['Please Choose', 'German'], array_column($targetConfig['items'], 'label'));
        self::assertSame(['', 'DE'], array_column($targetConfig['items'], 'value'));
        self::assertFalse($sourceConfig['readOnly']);
        self::assertFalse($targetConfig['readOnly']);
    }

    public function testDeepLKeyHintsOnlyShowTheConfiguredSource(): void
    {
        $apiKey = 'synthetic-test-key-for-visible-suffix';
        $this->withDeepLStatus($apiKey, [
            'isValid' => false,
            'error' => 'DeepL test error: ' . $apiKey,
        ], function (): void {
            $description = (new SiteTcaConfiguration())->getTca()['site']['columns']['deeplAuthKey']['description'];
            self::assertContains('Defined: Extension settings of autotranslate', explode(PHP_EOL, $description));
            self::assertStringContainsString('DeepL test error: [redacted]', $description);
            self::assertStringNotContainsString('visible-suffix', $description);

            $this->assertBatchDeepLKeyMessage(0, 'Extension settings of autotranslate', 'DeepL test error: [redacted]');
        });
    }

    public function testSiteKeyHintsShowTheRootPageOnASubpage(): void
    {
        $apiKey = 'synthetic-test-site-key-with-visible-suffix';
        $this->setUpContentForTranslation(['deeplAuthKey' => $apiKey]);
        $_REQUEST['site'] = 'provider-test';

        $this->withDeepLStatus($apiKey, ['isValid' => false, 'error' => 'DeepL test error'], function (): void {
            $this->assertBatchDeepLKeyMessage(2, 'Site configuration (root page 1)', 'DeepL test error');

            $description = (new SiteTcaConfiguration())->getTca()['site']['columns']['deeplAuthKey']['description'];
            self::assertContains('Defined: Site configuration (root page 1)', explode(PHP_EOL, $description));
            self::assertStringNotContainsString('visible-suffix', $description);
        });
    }

    private function assertBatchDeepLKeyMessage(int $pageUid, string $source, string $status): void
    {
        $controller = $this->getMockBuilder(BatchTranslationBaseController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addFlashMessage'])
            ->getMock();
        $controller->expects(self::once())->method('addFlashMessage')->with('DeepL API Key: ' . $source, $status);
        $pageUidProperty = new \ReflectionProperty(BatchTranslationBaseController::class, 'pageUid');
        $method = new \ReflectionMethod(BatchTranslationBaseController::class, 'addDeeplApiKeyInfoMessage');
        if (PHP_VERSION_ID < 80100) {
            $pageUidProperty->setAccessible(true);
            $method->setAccessible(true);
        }
        $pageUidProperty->setValue($controller, $pageUid);
        $method->invoke($controller);
    }

    public function testConfiguredProviderTranslatesAndStoresPlainTextAndRichText(): void
    {
        $this->setUpContentForTranslation();

        $result = GeneralUtility::makeInstance(Translator::class, 2)->translateWithResult('tt_content', 3, null, '1');
        self::assertSame(2, $result->getTranslatedFieldCount(), $result->getErrorSummary());
        $translated = Records::getRecordTranslation('tt_content', 3, 1);
        self::assertSame('Hallo', $translated['header']);
        self::assertSame('<p><a href="https://example.test/">Willkommen</a></p>', $translated['bodytext']);
    }

    public function testCreateOnlyBatchKeepsACorrectedTranslationAndCreatesAMissingOne(): void
    {
        $this->setUpContentForTranslation();
        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        $connection->insert('tt_content', [
            'uid' => 4, 'pid' => 2, 'CType' => 'text', 'header' => 'Editor correction',
            'sys_language_uid' => 1, 'l18n_parent' => 3,
        ]);
        $connection->insert('tt_content', ['uid' => 5, 'pid' => 2, 'CType' => 'text', 'header' => 'Welcome']);
        $item = new BatchItem();
        $item->setPid(2);
        $item->setSysLanguageUid(1);
        $item->setMode(Translator::TRANSLATE_MODE_CREATE_ONLY);
        $service = GeneralUtility::makeInstance(BatchTranslationService::class);

        self::assertTrue($service->translate($item), (string)$item->getError());
        self::assertSame('Editor correction', Records::getRecord('tt_content', 4, 'header'));
        self::assertSame('Hallo', Records::getRecordTranslation('tt_content', 5, 1, 'header'));

        self::assertTrue($service->translate($item), (string)$item->getError());
        self::assertStringContainsString('create-only', (string)$service->getLastNotice());
    }

    public function testCreateOnlyTranslatesTheFileReferenceCopiedWithTheParent(): void
    {
        $this->setUpContentWithFileReference('Welcome');
        $translator = GeneralUtility::makeInstance(Translator::class, 2);

        $result = $translator->translateWithResult('tt_content', 3, null, '1', Translator::TRANSLATE_MODE_CREATE_ONLY);

        self::assertSame('', $result->getErrorSummary());
        $parent = Records::getRecordTranslation('tt_content', 3, 1);
        $reference = Records::getRecordTranslation('sys_file_reference', 8, 1);
        self::assertIsArray($reference);
        self::assertSame('Hallo', $reference['title']);
        self::assertSame((int)$parent['uid'], (int)$reference['uid_foreign']);
    }

    public function testCreateOnlyKeepsAFileReferenceThatWasAlreadyTranslated(): void
    {
        [$translator] = $this->setUpPageMediaTranslation('title', 'parent');
        $reference = Records::getRecord('sys_file_reference', 9);

        $result = $translator->translateWithResult('pages', 2, null, '1', Translator::TRANSLATE_MODE_CREATE_ONLY);

        self::assertSame('', $result->getErrorSummary());
        self::assertStringContainsString('create-only', $result->getSkippedReasonSummary());
        self::assertSame($reference, Records::getRecord('sys_file_reference', 9));
    }

    public function testCreateOnlyCanRetryAfterTheProviderFailsOnAFileReference(): void
    {
        $title = 'A caption whose first translation fails';
        $this->setUpContentWithFileReference($title);
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['caching'] = '0';
        $provider = GeneralUtility::getContainer()->get(DemoTranslationProvider::class);
        $provider->failOnceFor = $title;
        $translator = GeneralUtility::makeInstance(Translator::class, 2);

        $failed = $translator->translateWithResult('tt_content', 3, null, '1', Translator::TRANSLATE_MODE_CREATE_ONLY);
        self::assertStringContainsString('Temporary provider failure', $failed->getErrorSummary());
        self::assertNull(Records::getRecordTranslation('tt_content', 3, 1));
        self::assertNull(Records::getRecordTranslation('sys_file_reference', 8, 1));

        $retry = GeneralUtility::makeInstance(Translator::class, 2)
            ->translateWithResult('tt_content', 3, null, '1', Translator::TRANSLATE_MODE_CREATE_ONLY);
        self::assertSame('', $retry->getErrorSummary());
        self::assertSame('Hallo', Records::getRecordTranslation('tt_content', 3, 1, 'header'));
        self::assertSame('demo', Records::getRecordTranslation('sys_file_reference', 8, 1, 'title'));
    }

    private function setUpContentWithFileReference(string $title): void
    {
        $this->setUpContentForTranslation([
            'autotranslateTtContentFileReferences' => 'image',
            'autotranslateSysFileReferenceTextfields' => 'title',
        ]);
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['additionalReferenceTables'] = 'sys_file_reference';
        Records::updateRecord('tt_content', 3, ['image' => 1]);

        $folder = Environment::getPublicPath() . '/fileadmin/';
        GeneralUtility::mkdir_deep($folder);
        file_put_contents($folder . 'test.gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
        $this->getConnectionPool()->getConnectionForTable('sys_file_storage')->insert('sys_file_storage', [
            'uid' => 1, 'name' => 'Test storage', 'driver' => 'Local', 'is_online' => 1, 'is_browsable' => 1,
            'configuration' => '<T3FlexForms><data><sheet index="sDEF"><language index="lDEF">'
                . '<field index="basePath"><value index="vDEF">fileadmin/</value></field>'
                . '<field index="pathType"><value index="vDEF">relative</value></field>'
                . '</language></sheet></data></T3FlexForms>',
        ]);
        $this->getConnectionPool()->getConnectionForTable('sys_file')->insert('sys_file', [
            'uid' => 42, 'storage' => 1, 'identifier' => '/test.gif', 'name' => 'test.gif', 'type' => 2,
        ]);
        $this->getConnectionPool()->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => 8, 'pid' => 2, 'tablenames' => 'tt_content', 'fieldname' => 'image',
            'uid_local' => 42, 'uid_foreign' => 3, 'title' => $title,
        ]);
    }

    public function testFileReferenceTranslationPreservesMetadataInheritance(): void
    {
        $this->setUpContentForTranslation([
            'autotranslateTtContentFileReferences' => 'image',
            'autotranslateSysFileReferenceTextfields' => 'alternative,title,description',
        ]);
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['additionalReferenceTables'] = 'sys_file_reference';
        $translator = GeneralUtility::makeInstance(Translator::class, 2);
        $initialResult = $translator->translateWithResult('tt_content', 3, null, '1');
        self::assertSame(2, $initialResult->getTranslatedFieldCount(), $initialResult->getErrorSummary());
        $localizedParent = Records::getRecordTranslation('tt_content', 3, 1);
        $this->getConnectionPool()->getConnectionForTable('tt_content')->update('tt_content', ['bodytext' => null], ['uid' => 3]);

        $references = $this->getConnectionPool()->getConnectionForTable('sys_file_reference');
        $common = ['pid' => 2, 'tablenames' => 'tt_content', 'fieldname' => 'image', 'uid_local' => 42];
        $references->insert('sys_file_reference', $common + [
            'uid' => 8,
            'uid_foreign' => 3,
            'alternative' => null,
            'title' => '',
            'description' => null,
        ]);
        $references->insert('sys_file_reference', $common + [
            'uid' => 9,
            'uid_foreign' => (int)$localizedParent['uid'],
            'sys_language_uid' => 1,
            'l10n_parent' => 8,
            'alternative' => null,
            'title' => 'Previous title',
            'description' => 'Existing translated override',
        ]);

        $result = $translator->translateWithResult('tt_content', 3, null, '1', Translator::TRANSLATE_MODE_BOTH, ['image', 'bodytext']);
        self::assertSame('', $result->getErrorSummary());
        $localizedReference = Records::getRecord('sys_file_reference', 9);
        self::assertNull($localizedReference['alternative']);
        self::assertSame('', $localizedReference['title']);
        self::assertSame('Existing translated override', $localizedReference['description']);
        self::assertSame('', Records::getRecord('tt_content', (int)$localizedParent['uid'], 'bodytext'));
    }

    public function testReparentingALocalizedFileReferenceRefreshesBothPageIndexes(): void
    {
        [$translator, $localizedPageUid] = $this->setUpPageMediaTranslation('', 'parent', 1);
        // Avoid an unrelated category save that would otherwise refresh the page index.
        unset($GLOBALS['TCA']['pages']['columns']['categories']);

        $referenceIndex = GeneralUtility::makeInstance(ReferenceIndexUpdater::class);
        $referenceIndex->registerForUpdate('pages', 1, 0);
        $referenceIndex->update();
        self::assertSame([9], $this->indexedMediaUids(1));
        self::assertSame([], $this->indexedMediaUids($localizedPageUid));

        $rootlineCache = GeneralUtility::makeInstance(CacheManager::class)->getCache('rootline');
        $rootlineCache->set('old-media-owner', true, ['pageId_1']);
        $rootlineCache->set('new-media-owner', true, ['pageId_2']);
        $rootlineCache->set('unaffected-page', true, ['pageId_42']);

        $result = $translator->translateWithResult('pages', 2, null, '1');
        self::assertSame('', $result->getErrorSummary());
        self::assertSame($localizedPageUid, (int)Records::getRecord('sys_file_reference', 9, 'uid_foreign'));
        self::assertSame([9], $this->indexedMediaUids($localizedPageUid));
        self::assertSame([], $this->indexedMediaUids(1));
        self::assertFalse($rootlineCache->has('old-media-owner'));
        self::assertFalse($rootlineCache->has('new-media-owner'));
        self::assertTrue($rootlineCache->has('unaffected-page'));
    }

    public function testHiddenFileReferenceFollowsParentWithoutTranslatedReferenceTextFields(): void
    {
        $this->assertHiddenFileReferenceFollowsParent('parent');
    }

    public function testHiddenFileReferenceFollowsTheImplicitParentState(): void
    {
        $this->assertHiddenFileReferenceFollowsParent(null);
    }

    private function assertHiddenFileReferenceFollowsParent(?string $mediaState): void
    {
        [$translator, $localizedPageUid] = $this->setUpPageMediaTranslation('', $mediaState);
        unset($GLOBALS['TCA']['pages']['columns']['categories']);
        $result = $translator->translateWithResult('pages', 2, null, '1');
        self::assertSame('', $result->getErrorSummary());
        self::assertSame(1, (int)Records::getRecord('sys_file_reference', 9, 'hidden'));
        self::assertSame([9], $this->indexedMediaUids($localizedPageUid));
        if (GeneralUtility::makeInstance(Typo3Version::class)->getMajorVersion() >= 13) {
            $indexedHidden = $this->getConnectionPool()->getConnectionForTable('sys_refindex')->executeQuery(
                "SELECT ref_hidden FROM sys_refindex WHERE tablename = 'pages' AND field = 'media' AND recuid = ? AND ref_uid = 9",
                [$localizedPageUid]
            )->fetchOne();
            self::assertSame(1, (int)$indexedHidden);
        }
    }

    public function testChangingFileReferenceVisibilityInvalidatesCachedRootlineMedia(): void
    {
        if (GeneralUtility::makeInstance(Typo3Version::class)->getMajorVersion() < 13) {
            self::markTestSkipped('Rootline media visibility uses the reference index in TYPO3 13 and later.');
        }

        [$translator, $localizedPageUid] = $this->setUpPageMediaTranslation('', 'parent');
        unset($GLOBALS['TCA']['pages']['columns']['categories']);
        $referenceIndex = GeneralUtility::makeInstance(ReferenceIndexUpdater::class);
        $referenceIndex->registerForUpdate('pages', $localizedPageUid, 0);
        $referenceIndex->update();

        $context = clone GeneralUtility::makeInstance(Context::class);
        $context->setAspect('language', new LanguageAspect(1, 1));
        $rootline = GeneralUtility::makeInstance(RootlineUtility::class, 2, '', $context)->get();
        self::assertSame('9', $rootline[array_key_first($rootline)]['media']);

        $result = $translator->translateWithResult('pages', 2, null, '1');
        self::assertSame('', $result->getErrorSummary());
        $rootline = GeneralUtility::makeInstance(RootlineUtility::class, 2, '', $context)->get();
        self::assertSame('', $rootline[array_key_first($rootline)]['media']);
    }

    public function testCustomMediaKeepsTheLocalizedFileReferenceVisibility(): void
    {
        [$translator] = $this->setUpPageMediaTranslation('title', 'custom');
        $result = $translator->translateWithResult('pages', 2, null, '1');
        self::assertSame('', $result->getErrorSummary());
        self::assertSame('Hallo', Records::getRecord('sys_file_reference', 9, 'title'));
        self::assertSame(0, (int)Records::getRecord('sys_file_reference', 9, 'hidden'));
    }

    public function testSavingParentPreservesCorrectedTextOfRelationOnlyChildren(): void
    {
        [$translator] = $this->setUpPageMediaTranslation('title,description', 'parent');
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['fieldsToCopy'] .= ', description';
        self::assertArrayNotHasKey('autotranslate_languages', $GLOBALS['TCA']['sys_file_reference']['columns']);
        Records::updateRecord('pages', 2, ['autotranslate_languages' => '1']);
        Records::updateRecord('sys_file_reference', 8, ['hidden' => 0, 'description' => 'Source caption']);
        Records::updateRecord('sys_file_reference', 9, ['description' => 'Corrected caption']);

        $save = static function (array $referenceFields): void {
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            $handler->start([
                'pages' => [2 => ['title' => 'Edited source page']],
                'sys_file_reference' => [8 => $referenceFields],
            ], []);
            $handler->process_datamap();
            self::assertSame([], $handler->errorLog);
        };

        $save(['hidden' => 1]);
        self::assertSame('Old title', Records::getRecord('sys_file_reference', 9, 'title'));
        self::assertSame('Corrected caption', Records::getRecord('sys_file_reference', 9, 'description'));
        self::assertSame(1, (int)Records::getRecord('sys_file_reference', 9, 'hidden'));

        $save(['title' => 'Welcome', 'description' => 'Source caption']);
        self::assertSame('Old title', Records::getRecord('sys_file_reference', 9, 'title'));
        self::assertSame('Corrected caption', Records::getRecord('sys_file_reference', 9, 'description'));

        $save(['title' => 'Changed source title', 'description' => 'Source caption']);
        self::assertSame('demo', Records::getRecord('sys_file_reference', 9, 'title'));
        self::assertSame('Corrected caption', Records::getRecord('sys_file_reference', 9, 'description'));

        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start(['pages' => [2 => ['media' => '8']]], []);
        $result = $translator->translateWithResult('pages', 2, $handler, '1', Translator::TRANSLATE_MODE_UPDATE_ONLY, ['media']);
        self::assertSame('', $result->getErrorSummary());
        self::assertSame('Corrected caption', Records::getRecord('sys_file_reference', 9, 'description'));

        $result = $translator->translateWithResult('pages', 2, null, '1');
        self::assertSame('', $result->getErrorSummary());
        self::assertSame('demo', Records::getRecord('sys_file_reference', 9, 'description'));
    }

    private function setUpPageMediaTranslation(string $textFields, ?string $mediaState, ?int $previousPageUid = null): array
    {
        $this->setUpContentForTranslation([
            'autotranslatePagesEnabled' => true,
            'autotranslatePagesTextfields' => 'title',
            'autotranslatePagesFileReferences' => 'media',
            'autotranslateSysFileReferenceTextfields' => $textFields,
        ]);
        $configuration = &$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate'];
        $configuration['additionalReferenceTables'] = 'sys_file_reference';
        $configuration['fieldsToCopy'] = 'pi_flexform, hidden';

        $translator = GeneralUtility::makeInstance(Translator::class, 2);
        $initialResult = $translator->translateWithResult('pages', 2, null, '1');
        self::assertSame('', $initialResult->getErrorSummary());
        $localizedPage = Records::getRecordTranslation('pages', 2, 1);
        self::assertIsArray($localizedPage);
        $localizedPageUid = (int)$localizedPage['uid'];
        Records::updateRecord('pages', 2, ['media' => 1]);
        Records::updateRecord('pages', $previousPageUid ?? $localizedPageUid, ['media' => 1]);
        Records::updateRecord('pages', $localizedPageUid, [
            'l10n_state' => $mediaState === null ? '{}' : json_encode(['media' => $mediaState]),
        ]);

        $this->getConnectionPool()->getConnectionForTable('sys_file')->insert('sys_file', [
            'uid' => 42, 'storage' => 0, 'identifier' => '/test.gif', 'name' => 'test.gif', 'type' => 2,
        ]);
        $references = $this->getConnectionPool()->getConnectionForTable('sys_file_reference');
        $common = ['pid' => 2, 'tablenames' => 'pages', 'fieldname' => 'media', 'uid_local' => 42];
        $references->insert('sys_file_reference', $common + [
            'uid' => 8, 'uid_foreign' => 2, 'title' => 'Welcome', 'hidden' => 1,
        ]);
        $references->insert('sys_file_reference', $common + [
            'uid' => 9, 'uid_foreign' => $previousPageUid ?? $localizedPageUid,
            'sys_language_uid' => 1, 'l10n_parent' => 8, 'title' => 'Old title', 'hidden' => 0,
        ]);

        return [$translator, $localizedPageUid];
    }

    private function indexedMediaUids(int $pageUid): array
    {
        $rows = $this->getConnectionPool()->getConnectionForTable('sys_refindex')->executeQuery(
            "SELECT ref_uid FROM sys_refindex WHERE tablename = 'pages' AND field = 'media' AND recuid = ? ORDER BY ref_uid",
            [$pageUid]
        )->fetchAllAssociative();

        return array_map('intval', array_column($rows, 'ref_uid'));
    }

    public function testDeepLQuotaOnlyBlocksUncachedContent(): void
    {
        $this->setUpContentForTranslation();

        $cache = GeneralUtility::makeInstance(TranslationCacheService::class);
        $headerKey = $cache->generateCacheKey(['Welcome'], 'EN', 'DE', ['split_sentences' => true]);
        $bodytextKey = $cache->generateCacheKey(
            ['<p><a href="https://example.test/">Welcome</a></p>'],
            'EN',
            'DE',
            ['split_sentences' => true, 'tag_handling' => 'html']
        );
        $cache->setCachedTranslation($headerKey, [new TextResult('Hallo', 'EN', 7)]);
        $cache->setCachedTranslation($bodytextKey, [new TextResult('<p>Willkommen</p>', 'EN', 7)]);

        $this->withExhaustedDeepLQuota(function (): void {
            $translator = GeneralUtility::makeInstance(Translator::class, 2);

            Records::updateRecord('tt_content', 3, ['header' => 'Uncached title']);
            $failedResult = $translator->translateWithResult('tt_content', 3, null, '1');
            self::assertStringContainsString('DeepL API Key has no characters left: 0', $failedResult->getErrorSummary());
            self::assertNull(Records::getRecordTranslation('tt_content', 3, 1));

            Records::updateRecord('tt_content', 3, ['header' => 'Welcome']);
            $translator = GeneralUtility::makeInstance(Translator::class, 2);
            $result = $translator->translateWithResult('tt_content', 3, null, '1', Translator::TRANSLATE_MODE_BOTH, ['header']);
            self::assertSame(2, $result->getTranslatedFieldCount(), $result->getErrorSummary());
            $translated = Records::getRecordTranslation('tt_content', 3, 1);
            self::assertSame('Hallo', $translated['header']);
            self::assertSame('<p>Willkommen</p>', $translated['bodytext']);

            Records::updateRecord('tt_content', 3, ['header' => 'New text']);
            $result = $translator->translateWithResult('tt_content', 3, null, '1');
            self::assertStringContainsString('DeepL API Key has no characters left: 0', $result->getErrorSummary());
            self::assertSame('Hallo', Records::getRecordTranslation('tt_content', 3, 1)['header']);
        });
    }

    public function testExhaustedDeepLQuotaDoesNotCreateAnUncachedInlineChild(): void
    {
        $this->setUpContentForTranslation();
        $result = GeneralUtility::makeInstance(Translator::class, 2)->translateWithResult('tt_content', 3, null, '1');
        self::assertSame(2, $result->getTranslatedFieldCount(), $result->getErrorSummary());
        $localizedParent = Records::getRecordTranslation('tt_content', 3, 1);

        $inlineField = 'autotranslate_test_children';
        $GLOBALS['TCA']['tt_content']['columns'][$inlineField]['config'] = [
            'type' => 'inline',
            'foreign_table' => 'tt_content',
            'foreign_field' => 'colPos',
        ];
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['additionalReferenceTables'] = 'tt_content';
        $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 8,
            'pid' => 2,
            'CType' => 'text',
            'colPos' => 3,
            'header' => 'New child',
        ]);

        $this->withExhaustedDeepLQuota(function () use ($inlineField, $localizedParent): void {
            $translator = GeneralUtility::makeInstance(Translator::class, 2);
            $result = $translator->translateWithResult('tt_content', 3, null, '1', Translator::TRANSLATE_MODE_BOTH, [$inlineField]);
            self::assertStringContainsString('DeepL API Key has no characters left: 0', $result->getErrorSummary());
            self::assertNull(Records::getRecordTranslation('tt_content', 8, 1));

            $cache = GeneralUtility::makeInstance(TranslationCacheService::class);
            $cacheKey = $cache->generateCacheKey(['New child'], 'EN', 'DE', ['split_sentences' => true]);
            $cache->setCachedTranslation($cacheKey, [new TextResult('Neues Kind', 'EN', 9)]);

            $result = $translator->translateWithResult('tt_content', 3, null, '1', Translator::TRANSLATE_MODE_BOTH, [$inlineField]);
            self::assertSame(1, $result->getTranslatedFieldCount(), $result->getErrorSummary());
            $localizedChild = Records::getRecordTranslation('tt_content', 8, 1);
            self::assertSame('Neues Kind', $localizedChild['header']);
            self::assertSame((int)$localizedParent['uid'], (int)$localizedChild['colPos']);
            $parentAfterRetry = Records::getRecordTranslation('tt_content', 3, 1);
            self::assertSame($localizedParent['header'], $parentAfterRetry['header']);
            self::assertSame($localizedParent['bodytext'], $parentAfterRetry['bodytext']);
        });
    }

    private function withExhaustedDeepLQuota(callable $test): void
    {
        $this->withDeepLStatus('offline-test-key', ['isValid' => true, 'charactersLeft' => 0], $test);
    }

    private function withDeepLStatus(string $apiKey, array $status, callable $test): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass'] = '';
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['apiKey'] = $apiKey;

        $apiKeyCheckCache = new \ReflectionProperty(DeeplApiHelper::class, 'apiKeyCheckCache');
        if (PHP_VERSION_ID < 80100) {
            $apiKeyCheckCache->setAccessible(true);
        }
        $previousKeyChecks = $apiKeyCheckCache->getValue();
        $apiKeyCheckCache->setValue(null, [$apiKey => $status + [
            'usage' => null,
            'charactersLeft' => null,
            'error' => null,
            'warning' => null,
        ]]);
        try {
            $test();
        } finally {
            $apiKeyCheckCache->setValue(null, $previousKeyChecks);
        }
    }

    private function setUpContentForTranslation(array $siteSettings = []): void
    {
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/pages.csv');
        $siteWriter = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
        GeneralUtility::makeInstance($siteWriter)->write('provider-test', $siteSettings + [
            'rootPageId' => 1,
            'base' => 'https://example.test/',
            'autotranslateTtContentEnabled' => true,
            'autotranslateTtContentTextfields' => 'header,bodytext',
            'languages' => [
                ['title' => 'English', 'enabled' => true, 'languageId' => 0, 'base' => '/', 'locale' => 'en_US.UTF-8', 'deeplSourceLang' => 'EN'],
                ['title' => 'German', 'enabled' => true, 'languageId' => 1, 'base' => '/de/', 'locale' => 'de_DE.UTF-8', 'deeplTargetLang' => 'DE'],
            ],
        ]);
        $this->getConnectionPool()->getConnectionForTable('be_users')->insert('be_users', [
            'uid' => 1,
            'username' => 'admin',
            'admin' => 1,
        ]);
        $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)
            ->createFromUserPreferences($GLOBALS['BE_USER']);
        $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 3,
            'pid' => 2,
            'CType' => 'text',
            'header' => 'Welcome',
            'bodytext' => '<p><a href="https://example.test/">Welcome</a></p>',
        ]);
    }

    public function testConfiguredProviderUpdatesFileMetadataWithoutADeepLKey(): void
    {
        $configuration = &$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate'];
        $configuration['enableFileMetadataTranslation'] = '1';
        $configuration['fileMetadataLanguageMapping'] = '0=EN,1=DE';
        $configuration['fileMetadataFields'] = 'title';
        $metadata = $this->getConnectionPool()->getConnectionForTable('sys_file_metadata');
        $metadata->insert('sys_file_metadata', ['uid' => 1, 'title' => 'Welcome', 'autotranslate_languages' => '1']);
        $metadata->insert('sys_file_metadata', ['uid' => 2, 'sys_language_uid' => 1, 'l10n_parent' => 1]);

        GeneralUtility::makeInstance(FileMetadataTranslationService::class)->translate(1);

        self::assertSame('Hallo', Records::getRecord('sys_file_metadata', 2, 'title'));
    }

    public function testCacheSeparatesProfilesWithinOneProviderClass(): void
    {
        $cache = GeneralUtility::makeInstance(TranslationCacheService::class);
        $firstProfile = new DemoTranslationProvider('first');
        $secondProfile = new DemoTranslationProvider('second');

        self::assertSame('first', $cache->translate($firstProfile, ['Greeting'], 'EN', 'DE')[0]->text);
        self::assertSame('second', $cache->translate($secondProfile, ['Greeting'], 'EN', 'DE')[0]->text);
        self::assertSame('second', $cache->translate($secondProfile, ['Greeting', 'Welcome'], 'EN', 'DE')[0]->text);
        self::assertSame(2, $secondProfile->translationCalls);
        self::assertSame('first', $cache->translate($firstProfile, ['Greeting'], 'EN', 'DE')[0]->text);
        self::assertSame(1, $firstProfile->translationCalls);
    }
}

final class DemoTranslationProvider implements TranslationProviderInterface
{
    public int $translationCalls = 0;
    public ?string $failOnceFor = null;
    private string $profile;

    public function __construct(string $profile = 'demo')
    {
        $this->profile = $profile;
    }

    public function translate(array $texts, ?string $sourceLanguage, string $targetLanguage, bool $html = false): array
    {
        ++$this->translationCalls;
        if ($this->failOnceFor !== null && in_array($this->failOnceFor, $texts, true)) {
            $this->failOnceFor = null;
            throw new \RuntimeException('Temporary provider failure.');
        }
        if ($html) {
            return array_map(
                static fn (string $text): TranslatedText => new TranslatedText(str_replace('>Welcome<', '>Willkommen<', $text)),
                $texts
            );
        }

        return array_map(
            fn (string $text): TranslatedText => new TranslatedText($text === 'Welcome' ? 'Hallo' : $this->profile),
            $texts
        );
    }

    public function getLanguages(string $type): array
    {
        return $type === 'source' ? [['English', 'EN']] : [['German', 'DE']];
    }

    public function getCacheIdentifier(): string
    {
        return $this->profile;
    }
}
