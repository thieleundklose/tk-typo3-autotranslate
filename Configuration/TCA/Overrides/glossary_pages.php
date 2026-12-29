<?php

use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

$relation = [
    'type' => 'group',
    'allowed' => 'tx_autotranslate_glossary',
    'maxitems' => 999,
];
if ((new Typo3Version())->getMajorVersion() < 12) {
    $relation['internal_type'] = 'db';
}

ExtensionManagementUtility::addTCAcolumns('pages', [
    'autotranslate_glossaries' => [
        'exclude' => true,
        'label' => 'Additional AutoTranslate glossaries',
        'description' => 'Add glossaries stored elsewhere to this page and its descendants.',
        'config' => $relation,
    ],
]);
ExtensionManagementUtility::addToAllTCAtypes('pages', 'autotranslate_glossaries');
