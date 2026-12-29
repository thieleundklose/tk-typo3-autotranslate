<?php
// used in TYPO3 v12

use ThieleUndKlose\Autotranslate\Controller\BatchTranslationController;

return [
    'web_autotranslate_glossary' => [
        'parent' => 'web',
        'access' => 'user',
        'workspaces' => 'live',
        'path' => '/module/autotranslate/glossary',
        'labels' => 'LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf',
        'extensionName' => 'Autotranslate',
        'icon' => 'EXT:autotranslate/Resources/Public/Icons/Backend.png',
        'controllerActions' => [
            \ThieleUndKlose\Autotranslate\Controller\GlossaryController::class => ['index'],
        ],
    ],
    'web_autotranslate' => [
        'parent' => 'web',
        'position' => [],
        'access' => 'user',
        'workspaces' => 'live',
        'path' => '/module/batchtranslation',
        'labels' => 'LLL:EXT:autotranslate/Resources/Private/Language/locallang_mod.xlf',
        'extensionName' => 'Autotranslate',
        'icon' => 'EXT:autotranslate/Resources/Public/Icons/Backend.png',
        'controllerActions' => [
            BatchTranslationController::class => [
                'default', 'showLogs', 'create'
            ]
        ],
    ],
];
