<?php

use ThieleUndKlose\Autotranslate\UserFunction\FormEngine\GlossaryLanguageItems;
use TYPO3\CMS\Core\Information\Typo3Version;

$legacy = (new Typo3Version())->getMajorVersion() < 12;
$labels = 'LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf:';
$requiredInput = $legacy
    ? ['type' => 'input', 'eval' => 'trim,required']
    : ['type' => 'input', 'eval' => 'trim', 'required' => true];
$languageSelect = [
    'type' => 'select',
    'renderType' => 'selectSingle',
    'items' => [$legacy ? [$labels . 'language.choose', ''] : ['label' => $labels . 'language.choose', 'value' => '']],
    'itemGroups' => [
        'siteLanguages' => $labels . 'language.group.site',
        'otherLanguages' => $labels . 'language.group.other',
    ],
    'itemsProcFunc' => GlossaryLanguageItems::class . '->itemsProcFunc',
];

return [
    'ctrl' => [
        'title' => 'AutoTranslate glossary',
        'label' => 'title',
        'typeicon_classes' => ['default' => 'autotranslate-extension'],
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'enablecolumns' => ['disabled' => 'hidden'],
        'security' => ['ignorePageTypeRestriction' => true],
        'searchFields' => 'title',
        'setToDefaultOnCopy' => 'published_terms',
    ],
    'types' => ['1' => ['showitem' => 'title, source_language, target_language, is_global, hidden, entries']],
    'columns' => [
        'title' => ['label' => 'Title', 'config' => $requiredInput],
        'source_language' => ['label' => $labels . 'language.source', 'config' => $languageSelect],
        'target_language' => ['label' => $labels . 'language.target', 'config' => $languageSelect],
        'hidden' => ['label' => 'Hide glossary', 'config' => ['type' => 'check']],
        'is_global' => [
            'exclude' => true,
            'label' => 'Global glossary',
            'description' => 'Allows this glossary to be assigned outside its own site.',
            'config' => ['type' => 'check'],
        ],
        'entries' => [
            'label' => 'Terms',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_autotranslate_glossary_entry',
                'foreign_field' => 'glossary',
                'appearance' => ['collapseAll' => true],
            ],
        ],
    ],
];
