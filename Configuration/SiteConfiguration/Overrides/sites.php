<?php

use ThieleUndKlose\Autotranslate\Translation\TranslationProviderFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use ThieleUndKlose\Autotranslate\Utility\TranslationHelper;
use ThieleUndKlose\Autotranslate\Utility\SlugUtility;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

$configuredSite = isset($_REQUEST['site'])
    ? GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($_REQUEST['site'])
    : null;
$siteConfiguration = $configuredSite !== null ? $configuredSite->getConfiguration() : null;

$palettes = [];

$usesCustomProvider = TranslationProviderFactory::usesCustomProvider();
$deeplAuthKeyDescription = [$usesCustomProvider
    ? 'AutoTranslate uses the configured translation provider.'
    : 'Enter your generated API key or generate a new one at https://www.deepl.com/account/'];

if (!empty($siteConfiguration['deeplAuthKey'])) {
    $source = 'Site configuration (root page ' . $configuredSite->getRootPageId() . ')';
    $apiKey = $siteConfiguration['deeplAuthKey'];
} else {
    list('key' => $apiKey, 'source' => $source) = TranslationHelper::apiKey();
}

$providerStatus = TranslationProviderFactory::checkConfiguration($apiKey);
if ($source && !$usesCustomProvider) {
    $deeplAuthKeyDescription[] = 'Defined: ' . $source;
}
if ($providerStatus['usage']) {
    $usage = $providerStatus['usage'];
    $usage = str_replace(PHP_EOL, ' ', $usage);
    $usage = str_replace('Characters: ', '', $usage);
    $deeplAuthKeyDescription[] = $usage. ' Characters';
}
if ($providerStatus['error']) {
    $deeplAuthKeyDescription[] = $apiKey && !$usesCustomProvider
        ? str_replace($apiKey, '[redacted]', $providerStatus['error'])
        : $providerStatus['error'];
}

// add deepl auth key
$GLOBALS['SiteConfiguration']['site']['columns']['deeplAuthKey'] = [
    'label' => 'DeepL API key (overwrites the one from the extension settings to use a special key for this page configuration)',
    'description' => implode(PHP_EOL, $deeplAuthKeyDescription),
    'config' => [
        'type' => 'input',
        'size' => 50,
        'eval' => 'trim',
        'readOnly' => $usesCustomProvider,
    ],
];
$palettes['deeplAuthKey'] = ['showitem' => 'deeplAuthKey'];

$GLOBALS['SiteConfiguration']['site']['columns']['autotranslateUseDeeplGlossary'] = [
    'label' => 'Enable the use of the DeepL Translate glossary',
    'description' => 'In TYPO3 >= v12 you can use DeepL Glossaries from https://extensions.typo3.org/extension/deepltranslate_glossary',
    'config' => [
        'type' => 'check',
        'renderType' => 'checkboxToggle',
        'default' => 0,
        'readOnly' => !ExtensionManagementUtility::isLoaded('deepltranslate_glossary'),
        'items' => [
            [
                0 => '',
                1 => ''
            ]
        ]
    ],
];
$palettes['deeplGlossary'] = ['showitem' => 'autotranslateUseDeeplGlossary'];

// add translateable tables
$tablesToTranslate = TranslationHelper::tablesToTranslate();

$possibleTranslationLanguages = array_map(function ($v) {
    return $v['languageId'] . ' => ' . ( isset($v['title']) ? $v['title'] : 'no title defined' );
}, TranslationHelper::possibleTranslationLanguages($siteConfiguration['languages'] ?? []));
$possibleTranslationLanguagesDescription = !empty($possibleTranslationLanguages) ? 'Comma seperated list of language uids. (' . implode(', ', $possibleTranslationLanguages) . ')' : 'First define Languages in Site Configuration.';

foreach ($tablesToTranslate as $table) {
    $tableUpperCamelCase = GeneralUtility::underscoredToUpperCamelCase($table);

    $additionalFields = [];

    $fieldname = TranslationHelper::configurationFieldname($table,'enabled');
    $GLOBALS['SiteConfiguration']['site']['columns'][$fieldname] = [
        'label' => 'Enable Autotranslation for '.$tableUpperCamelCase,
        'config' => [
            'type' => 'check',
            'renderType' => 'checkboxToggle',
            'default' => 0,
            'items' => [
                [
                    0 => '',
                    1 => ''
                ]
            ]
        ],
    ];
    $additionalFields[] = $fieldname;

    $fieldname = TranslationHelper::configurationFieldname($table, 'languages');
    $GLOBALS['SiteConfiguration']['site']['columns'][$fieldname] = [
        'label' => 'Translate into the following languages by default',
        'description' => $possibleTranslationLanguagesDescription,
        'config' => [
            'type' => 'input',
            'size' => 20,
            'eval' => 'trim'
        ],
    ];
    $additionalFields[] = $fieldname;

    if ($table === 'pages' && !empty(SlugUtility::slugFields('pages'))) {
        $GLOBALS['SiteConfiguration']['site']['columns']['autotranslatePagesUpdateSlug'] = [
            'label' => 'Update source and translated page slugs when their titles change',
            'description' => 'Regenerates the source page slug when a slug generator field changes, even without selected translation languages, and during batch translation of page titles. Updates translated slugs after translation. Uses TYPO3 DataHandler so EXT:redirects can update subpage paths. Existing custom slugs may be replaced.',
            'config' => [
                'type' => 'check',
                'renderType' => 'checkboxToggle',
                'default' => 0,
                'items' => [[0 => '', 1 => '']],
            ],
        ];
        $additionalFields[] = 'autotranslatePagesUpdateSlug';
    }

    // only show if there are textfields to translate
    if (!empty(TranslationHelper::unusedTranslateableColumns($table, '', TranslationHelper::COLUMNS_TRANSLATEABLE_GROUP_TEXTFIELD))) {
        $fieldname = TranslationHelper::configurationFieldname($table,'textfields');
        $fieldsUnusedTextField = TranslationHelper::unusedTranslateableColumns($table, $siteConfiguration[$fieldname] ?? '', TranslationHelper::COLUMNS_TRANSLATEABLE_GROUP_TEXTFIELD);
        $descriptionAppendix = !empty($fieldsUnusedTextField) ? PHP_EOL . ' Unused: ' . implode(', ', $fieldsUnusedTextField) : '';
        $GLOBALS['SiteConfiguration']['site']['columns'][$fieldname] = [
            'label' => 'Text fields',
            'description' => 'Comma seperated list of columns.' . $descriptionAppendix,
            'config' => [
                'type' => 'text',
                'cols' => 80,
                'rows' => 5,
                'eval' => 'trim'
            ],
        ];
        $additionalFields[] = $fieldname;
    }

    // only show if there are file references to translate
    if (!empty(TranslationHelper::unusedTranslateableColumns($table, '', TranslationHelper::COLUMNS_TRANSLATEABLE_GROUP_FILEREFERENCE))) {
        $fieldname = TranslationHelper::configurationFieldname($table,'fileReferences');
        $fieldsUnusedFileReference = TranslationHelper::unusedTranslateableColumns($table, $siteConfiguration[$fieldname] ?? '', TranslationHelper::COLUMNS_TRANSLATEABLE_GROUP_FILEREFERENCE);
        $descriptionAppendix = !empty($fieldsUnusedFileReference) ? PHP_EOL . ' Unused: ' . implode(', ', $fieldsUnusedFileReference) : '';
        $GLOBALS['SiteConfiguration']['site']['columns'][$fieldname] = [
            'label' => 'File references',
            'description' => 'Comma seperated list of columns.' . $descriptionAppendix,
            'config' => [
                'type' => 'text',
                'cols' => 80,
                'rows' => 5,
                'eval' => 'trim'
            ],
        ];
        $additionalFields[] = $fieldname;
    }

    if (!empty($additionalFields)) {
        $palettes['autotranslate' . $tableUpperCamelCase] = ['showitem' => implode(', --linebreak--, ', $additionalFields)];
    }
}

$referenceTablesToTranslate = TranslationHelper::additionalReferenceTables();
foreach ($referenceTablesToTranslate as $table) {
    if (in_array($table, $tablesToTranslate, true)) {
        continue;
    }

    $tableUpperCamelCase = GeneralUtility::underscoredToUpperCamelCase($table);
    $additionalFields = [];

    if (!empty(TranslationHelper::unusedTranslateableColumns($table, '', TranslationHelper::COLUMNS_TRANSLATEABLE_GROUP_TEXTFIELD))) {
        $fieldname = TranslationHelper::configurationFieldname($table,'textfields');
        $fieldsUnusedTextField = TranslationHelper::unusedTranslateableColumns($table, $siteConfiguration[$fieldname] ?? '', TranslationHelper::COLUMNS_TRANSLATEABLE_GROUP_TEXTFIELD);
        $descriptionAppendix = !empty($fieldsUnusedTextField) ? PHP_EOL . ' Unused: ' . implode(', ', $fieldsUnusedTextField) : '';
        $GLOBALS['SiteConfiguration']['site']['columns'][$fieldname] = [
            'label' => 'Autotranslation textfields for '.$tableUpperCamelCase,
            'description' => 'Comma seperated list of columns.' . $descriptionAppendix,
            'config' => [
                'type' => 'text',
                'cols' => 80,
                'rows' => 5,
                'eval' => 'trim'
            ],
        ];
        $additionalFields[] = $fieldname;
    }

    if (!empty(TranslationHelper::unusedTranslateableColumns($table, '', TranslationHelper::COLUMNS_TRANSLATEABLE_GROUP_FILEREFERENCE))) {
        $fieldname = TranslationHelper::configurationFieldname($table,'fileReferences');
        $fieldsUnusedFileReference = TranslationHelper::unusedTranslateableColumns($table, $siteConfiguration[$fieldname] ?? '', TranslationHelper::COLUMNS_TRANSLATEABLE_GROUP_FILEREFERENCE);
        $descriptionAppendix = !empty($fieldsUnusedFileReference) ? PHP_EOL . ' Unused: ' . implode(', ', $fieldsUnusedFileReference) : '';
        $GLOBALS['SiteConfiguration']['site']['columns'][$fieldname] = [
            'label' => 'Autotranslation file relation fields for '.$tableUpperCamelCase,
            'description' => 'Comma separated list of file relation columns.' . $descriptionAppendix,
            'config' => [
                'type' => 'text',
                'cols' => 80,
                'rows' => 5,
                'eval' => 'trim'
            ],
        ];
        $additionalFields[] = $fieldname;
    }

    if (!empty($additionalFields)) {
        $palettes['autotranslate' . $tableUpperCamelCase] = ['showitem' => implode(', --linebreak--, ', $additionalFields)];
    }
}

$GLOBALS['SiteConfiguration']['site']['palettes'] = array_merge($GLOBALS['SiteConfiguration']['site']['palettes'], $palettes);
$showItem = ',--palette--;;' . implode(',--palette--;;', array_keys($palettes));
$GLOBALS['SiteConfiguration']['site']['types']['0']['showitem'] .= ', --div--;Autotranslate' . $showItem;

// Settings for the source language
$deeplSourceLangItems = [];

if (!$providerStatus['isValid']) {
    $deeplSourceLangItems[] = [$usesCustomProvider ? 'Check the translation provider settings' : 'Please define valid DeepL api key first', ''];
} else {
    $deeplSourceLangItems[] = ['Please Choose'];
    $deeplSourceLangItems = array_merge(
        $deeplSourceLangItems,
        TranslationProviderFactory::getCachedLanguages($apiKey, 'source')
    );
}

$GLOBALS['SiteConfiguration']['site_language']['columns']['deeplSourceLang'] = [
    'label' => 'Source language (ISO code)',
    'displayCond' => 'FIELD:languageId:=:0',
    'description' => 'Select the source language for translations. The automatic language detection may be inaccurate for individual words.',
    'config' => [
        'type' => 'select',
        'renderType' => 'selectSingle',
        'items' => $deeplSourceLangItems,
        'minitems' => 0,
        'maxitems' => 1,
        'size' => 1,
        'readOnly' => !$providerStatus['isValid'] || count($deeplSourceLangItems) === 1,
    ],
];

// Settings for the target language
$deeplTargetLangItems = [];
if (!$providerStatus['isValid']) {
    $deeplTargetLangItems[] = [$usesCustomProvider ? 'Check the translation provider settings' : 'Please define valid DeepL api key first', ''];
} else {
    $deeplTargetLangItems[] = ['Please Choose'];
    $deeplTargetLangItems = array_merge(
        $deeplTargetLangItems,
        TranslationProviderFactory::getCachedLanguages($apiKey, 'target')
    );
}

$GLOBALS['SiteConfiguration']['site_language']['columns']['deeplTargetLang'] = [
    'label' => 'Target language (ISO code)',
    'displayCond' => 'FIELD:languageId:>:0',
    'description' => 'Select the target language for translations.',
    'config' => [
        'type' => 'select',
        'renderType' => 'selectSingle',
        'items' => $deeplTargetLangItems,
        'minitems' => 0,
        'maxitems' => 1,
        'size' => 1,
        'readOnly' => !$providerStatus['isValid'] || count($deeplTargetLangItems) === 1,
    ],
];

$GLOBALS['SiteConfiguration']['site_language']['palettes']['autotranslate'] = [
    'showitem' => 'deeplSourceLang,deeplTargetLang',
];

$GLOBALS['SiteConfiguration']['site_language']['types']['1']['showitem'] = str_replace(
    '--palette--;;default,',
    '--palette--;;default, --palette--;LLL:EXT:autotranslate/Resources/Private/Language/locallang.xlf:site_configuration.language.title;autotranslate,',
    $GLOBALS['SiteConfiguration']['site_language']['types']['1']['showitem']
);
