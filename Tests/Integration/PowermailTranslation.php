<?php

declare(strict_types=1);

// Development installations only; see README.md for prerequisites and side effects.
use ThieleUndKlose\Autotranslate\Hooks\DataHandler as TranslationHook;
use ThieleUndKlose\Autotranslate\Utility\Records;
use ThieleUndKlose\Autotranslate\Utility\Translator;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility as GU;

$loader = require (getenv('TYPO3_TEST_ROOT') ?: '/var/www/html') . '/vendor/autoload.php';
SystemEnvironmentBuilder::run(1, SystemEnvironmentBuilder::REQUESTTYPE_CLI);
Bootstrap::init($loader);
$GLOBALS['BE_USER'] = GU::makeInstance(BackendUserAuthentication::class);
$GLOBALS['BE_USER']->user = ['uid' => 1, 'admin' => 1];
$GLOBALS['BE_USER']->workspace = 0;
Bootstrap::initializeLanguageObject();
Bootstrap::loadExtTables();

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function property(string $class, string $name): ReflectionProperty
{
    $property = new ReflectionProperty($class, $name);
    if (PHP_VERSION_ID < 80100) {
        $property->setAccessible(true);
    }
    return $property;
}

class ProbeTranslator extends Translator
{
    public static array $calls = [];

    public function __construct(int $pid)
    {
        parent::__construct($pid);
        property(Translator::class, 'deeplApiKeyDetails')->setValue($this, [
            'error' => null, 'isValid' => true, 'charactersLeft' => 999999,
        ]);
    }

    public function translateRecordProperties(array $record, int $lang, array $columns, string $table, int $localizedUid): array
    {
        $translated = [];
        foreach ($columns as $column) {
            if (!empty($record[$column])) {
                self::$calls[] = "$table:{$record['uid']}:$lang:$column";
                $translated[$column] = 'TEST ' . $record[$column];
            }
        }
        $counter = property(Translator::class, 'translatedFieldCount');
        $counter->setValue($this, $counter->getValue($this) + count($translated));
        return $translated;
    }
}

$mode = getenv('TRANSLATION_TEST_MODE') ?: 'both';
$pageId = (int)(getenv('TRANSLATION_TEST_PID') ?: 7);
$formTable = 'tx_powermail_domain_model_form';
$pageTable = 'tx_powermail_domain_model_page';
$fieldTable = 'tx_powermail_domain_model_field';
$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][Translator::class]['className'] = ProbeTranslator::class;
$config = &$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate'];
$config['additionalTables'] = implode(',', [$formTable, $pageTable, $fieldTable]);
$config['additionalReferenceTables'] = implode(',', ['sys_file_reference', $pageTable, $fieldTable]);
$foreignRelationModes = ['foreign-table-field', 'foreign-match-fields'];
$relationFilter = [];
if ($mode === 'foreign-table-field') {
    $GLOBALS['TCA'][$formTable]['columns']['pages']['config']['foreign_table_field'] = 'css';
    $relationFilter = ['css' => 'pages'];
} elseif ($mode === 'foreign-match-fields') {
    $GLOBALS['TCA'][$formTable]['columns']['pages']['config']['foreign_match_fields'] = ['css' => 'main'];
    $relationFilter = ['css' => 'other'];
}
if ($mode === 'reference') {
    $config['additionalTables'] = $formTable;
} elseif (in_array($mode, ['main', 'main-existing'], true)) {
    $config['additionalReferenceTables'] = 'sys_file_reference';
}

if (in_array($mode, ['languages', 'disjoint'], true)) {
    $finder = new class extends SiteFinder implements \TYPO3\CMS\Core\SingletonInterface {};
    $site = $finder->getSiteByPageId($pageId);
    $configuration = $site->getConfiguration();
    $language = $configuration['languages'][1];
    $language['languageId'] = 2;
    $language['base'] = '/test-fr/';
    $language['locale'] = 'fr_FR.UTF-8';
    $language['deeplTargetLang'] = 'FR';
    $configuration['languages'][] = $language;
    $sites = $finder->getAllSites();
    $sites[$site->getIdentifier()] = new Site($site->getIdentifier(), $site->getRootPageId(), $configuration);
    property(SiteFinder::class, 'sites')->setValue($finder, $sites);
    GU::setSingletonInstance(SiteFinder::class, $finder);
}

$connection = GU::makeInstance(ConnectionPool::class)->getConnectionForTable($formTable);
$connection->beginTransaction();
try {
    $map = [
        $formTable => ['NEWform' => [
            'pid' => $pageId, 'title' => 'Probe form', 'pages' => 'NEWpage', 'autotranslate_languages' => '1',
        ]],
        $pageTable => ['NEWpage' => [
            'pid' => $pageId, 'title' => 'Probe page',
            'autotranslate_languages' => in_array($mode, ['languages', 'disjoint'], true) ? ($mode === 'disjoint' ? '2' : '1,2') : '1',
            'autotranslate_exclude' => in_array($mode, ['excluded', 'reference'], true) ? 1 : 0,
        ]],
    ];
    if ($mode === 'nested') {
        $map[$pageTable]['NEWpage']['fields'] = 'NEWfield';
        $map[$fieldTable]['NEWfield'] = [
            'pid' => $pageId, 'title' => 'Probe field', 'type' => 'input', 'autotranslate_languages' => '1',
        ];
    }
    $handler = GU::makeInstance(DataHandler::class);
    $handler->start($map, []);
    if (in_array($mode, array_merge(['existing', 'collapsed', 'main-existing'], $foreignRelationModes), true)) {
        TranslationHook::runWithSuspendedHook(static function () use ($handler): void {
            $handler->process_datamap();
        });
        $ids = $handler->substNEWwithIDs;
        if ($relationFilter !== []) {
            $connection->insert($pageTable, $relationFilter + [
                'pid' => $pageId,
                'form' => $ids['NEWform'],
                'title' => 'Unrelated page',
            ]);
            $unrelatedUid = (int)$connection->lastInsertId();
        }
        $handler = GU::makeInstance(DataHandler::class);
        $map = [$formTable => [$ids['NEWform'] => ['title' => 'Probe form']]];
        if ($mode !== 'collapsed') {
            $map[$pageTable] = [$ids['NEWpage'] => ['title' => 'Probe page']];
        }
        $handler->start($map, []);
        $handler->process_datamap();
        $handler->substNEWwithIDs = $ids;
    } else {
        $handler->process_datamap();
    }
    $formUid = $handler->substNEWwithIDs['NEWform'];
    $pageUid = $handler->substNEWwithIDs['NEWpage'];
    $form = Records::getRecordTranslation($formTable, $formUid, 1);
    $page = Records::getRecordTranslation($pageTable, $pageUid, 1);
    check($handler->errorLog === [], 'DataHandler errors: ' . json_encode($handler->errorLog));
    check($form && $page && (int)$page['form'] === (int)$form['uid'], 'Broken parent relation');
    if (isset($unrelatedUid)) {
        check(Records::getRecordTranslation($pageTable, $unrelatedUid, 1) === null, 'Unrelated child was translated');
        $expectedRelationValue = $mode === 'foreign-table-field' ? $formTable : 'main';
        check($page['css'] === $expectedRelationValue, 'Translated child lost its relation discriminator');
    }
    $expected = $mode === 'excluded' ? 1 : (in_array($mode, ['nested', 'languages', 'disjoint'], true) ? 3 : 2);
    check(count(ProbeTranslator::$calls) === $expected, 'Unexpected calls: ' . json_encode(ProbeTranslator::$calls));
    check(count(array_unique(ProbeTranslator::$calls)) === $expected, 'Duplicate field translations');
    check($mode === 'excluded' || $page['title'] === 'TEST Probe page', 'Child title not translated');
    if ($mode === 'nested') {
        $field = Records::getRecordTranslation($fieldTable, $handler->substNEWwithIDs['NEWfield'], 1);
        check($field && (int)$field['page'] === (int)$page['uid'], 'Broken nested relation');
    }
    if (in_array($mode, ['languages', 'disjoint'], true)) {
        $french = Records::getRecordTranslation($pageTable, $pageUid, 2);
        check($french && $french['title'] === 'TEST Probe page', 'Independent additional language missing');
    }

    ProbeTranslator::$calls = [];
    $edit = GU::makeInstance(DataHandler::class);
    $edit->start([$pageTable => [$pageUid => ['title' => 'Edited page']]], []);
    $edit->process_datamap();
    $expected = in_array($mode, ['excluded', 'reference'], true) ? 0 : ($mode === 'languages' ? 2 : 1);
    check(count(ProbeTranslator::$calls) === $expected, 'Unexpected individual edit calls: ' . json_encode(ProbeTranslator::$calls));

    ProbeTranslator::$calls = [];
    $unchanged = GU::makeInstance(DataHandler::class);
    $unchanged->start([
        $formTable => [$formUid => ['title' => 'Probe form']],
        $pageTable => [$pageUid => ['title' => 'Edited page']],
    ], []);
    $unchanged->process_datamap();
    if ($mode !== 'reference') {
        check(ProbeTranslator::$calls === [], 'Unchanged save translated fields: ' . json_encode(ProbeTranslator::$calls));
    }
    if ($mode === 'both') {
        ProbeTranslator::$calls = [];
        $standalone = GU::makeInstance(DataHandler::class);
        $standalone->start([$pageTable => ['NEWstandalone' => [
            'pid' => $pageId, 'title' => 'Standalone page', 'autotranslate_languages' => '1',
        ]]], []);
        $standalone->process_datamap();
        $translated = Records::getRecordTranslation($pageTable, $standalone->substNEWwithIDs['NEWstandalone'], 1);
        check($translated && $translated['title'] === 'TEST Standalone page', 'Standalone page not translated');
        check(count(ProbeTranslator::$calls) === 1, 'Standalone page translated more than once');
    }
    echo "PASS $mode: creation, relations, call counts, individual edit, unchanged save\n";
} finally {
    $connection->rollBack();
}
