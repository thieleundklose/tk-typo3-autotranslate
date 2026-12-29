<?php
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

defined('TYPO3') or die();

$versionInformation = GeneralUtility::makeInstance(Typo3Version::class);

if ($versionInformation->getMajorVersion() < 12) {
    ExtensionManagementUtility::allowTableOnStandardPages(
        'tx_autotranslate_batch_item',
    );
    ExtensionManagementUtility::allowTableOnStandardPages('tx_autotranslate_glossary');
    ExtensionManagementUtility::allowTableOnStandardPages('tx_autotranslate_glossary_entry');

    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerModule(
        'autotranslate',
        'web',
        'glossary',
        '',
        [\ThieleUndKlose\Autotranslate\Controller\GlossaryController::class => 'index'],
        [
            'access' => 'user',
            'icon' => 'EXT:autotranslate/Resources/Public/Icons/Backend.png',
            'labels' => 'LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf',
        ]
    );

    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerModule(
        'autotranslate',
        'web',
        'm1',
        '',
        [
            \ThieleUndKlose\Autotranslate\Controller\BatchTranslationLegacyController::class =>
                'defaultLegacy, showLogsLegacy, create'
        ],
        [
            'access' => 'user',
            'icon' => 'EXT:autotranslate/Resources/Public/Icons/Backend.png',
            'labels' => 'LLL:EXT:autotranslate/Resources/Private/Language/locallang_mod.xlf',
        ]
    );
}
