<?php
defined('TYPO3') or die();

$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['nodeRegistry'][1743411230] = [
    'nodeName' => 'autotranslateOriginalSiteIdentifier',
    'priority' => 40,
    'class' => \ThieleUndKlose\Autotranslate\UserFunction\FormEngine\OriginalSiteIdentifier::class,
];

$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['formDataGroup']['siteConfiguration']
    [\ThieleUndKlose\Autotranslate\UserFunction\FormEngine\SiteConfigurationRevisionData::class] = [
        'before' => [\TYPO3\CMS\Backend\Form\FormDataProvider\SiteDatabaseEditRow::class],
    ];

$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['formDataGroup']['siteConfiguration']
    [\ThieleUndKlose\Autotranslate\UserFunction\FormEngine\SiteLanguageGlossaryData::class] = [
        'depends' => [\TYPO3\CMS\Backend\Form\FormDataProvider\SiteDatabaseEditRow::class],
        'before' => [\TYPO3\CMS\Backend\Form\FormDataProvider\TcaSelectItems::class],
    ];

$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['autotranslate'] =
    \ThieleUndKlose\Autotranslate\Hooks\DataHandler::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['autotranslate'] =
    \ThieleUndKlose\Autotranslate\Hooks\DataHandler::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['autotranslateGlossary'] =
    \ThieleUndKlose\Autotranslate\Hooks\GlossaryDataHandler::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['autotranslateGlossary'] =
    \ThieleUndKlose\Autotranslate\Hooks\GlossaryDataHandler::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['autotranslateGlossaryPageMove'] =
    \ThieleUndKlose\Autotranslate\Hooks\GlossaryPageMove::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['moveRecordClass']['autotranslateGlossaryPageMove'] =
    \ThieleUndKlose\Autotranslate\Hooks\GlossaryPageMove::class;
$GLOBALS['TYPO3_CONF_VARS']['LOG']['ThieleUndKlose']['Autotranslate']['Command']['BatchTranslation']['writerConfiguration'] = [
    \Psr\Log\LogLevel::INFO => [
        \TYPO3\CMS\Core\Log\Writer\DatabaseWriter::class => [
            'logTable' => 'tx_autotranslate_log',
        ],
    ],
];
$GLOBALS['TYPO3_CONF_VARS']['LOG']['ThieleUndKlose']['Autotranslate']['Hooks']['DataHandler']['writerConfiguration'] = [
    \Psr\Log\LogLevel::DEBUG => [
        \TYPO3\CMS\Core\Log\Writer\DatabaseWriter::class => [
            'logTable' => 'tx_autotranslate_log',
        ],
    ],
];
$GLOBALS['TYPO3_CONF_VARS']['LOG']['ThieleUndKlose']['Autotranslate']['Utility']['LogUtility']['writerConfiguration'] = [
    \Psr\Log\LogLevel::DEBUG => [
        \TYPO3\CMS\Core\Log\Writer\DatabaseWriter::class => [
            'logTable' => 'tx_autotranslate_log',
        ],
    ],
];
$GLOBALS['TYPO3_CONF_VARS']['LOG']['ThieleUndKlose']['Autotranslate']['Utility']['Translator']['writerConfiguration'] = [
    \Psr\Log\LogLevel::DEBUG => [
        \TYPO3\CMS\Core\Log\Writer\DatabaseWriter::class => [
            'logTable' => 'tx_autotranslate_log',
        ],
    ],
];
$GLOBALS['TYPO3_CONF_VARS']['LOG']['ThieleUndKlose']['Autotranslate']['Service']['BatchTranslationService']['writerConfiguration'] = [
    \Psr\Log\LogLevel::INFO => [
        \TYPO3\CMS\Core\Log\Writer\DatabaseWriter::class => [
            'logTable' => 'tx_autotranslate_log',
        ],
    ],
];
$GLOBALS['TYPO3_CONF_VARS']['LOG']['ThieleUndKlose']['Autotranslate']['Service']['FileMetadataTranslationService']['writerConfiguration'] = [
    \Psr\Log\LogLevel::INFO => [
        \TYPO3\CMS\Core\Log\Writer\DatabaseWriter::class => [
            'logTable' => 'tx_autotranslate_log',
        ],
    ],
];

$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['scheduler']['tasks'][\TYPO3\CMS\Scheduler\Task\TableGarbageCollectionTask::class]['options']['tables']['tx_autotranslate_log'] = [
    'dateField' => 'time_micro',
    'expirePeriod' => 180,
];

// xlass optional 3rd party extension to use apiKey dependent on site config
$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][\WebVision\Deepltranslate\Core\Configuration::class] = [
    'className' => \ThieleUndKlose\Autotranslate\Xclass\Deepltranslate\Core\Configuration::class,
];

$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['autotranslate'] = [
    'backend' => \TYPO3\CMS\Core\Cache\Backend\FileBackend::class,
];

$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['autotranslate_cache'] = [
    'backend' => \TYPO3\CMS\Core\Cache\Backend\FileBackend::class,
];

$GLOBALS['TYPO3_CONF_VARS']['BE']['customPermOptions']['autotranslateGlossary'] = [
    'header' => 'LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf:permissions.header',
    'items' => [
        'publish' => ['LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf:permissions.publish'],
        'synchronize' => ['LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf:permissions.synchronize'],
    ],
];
