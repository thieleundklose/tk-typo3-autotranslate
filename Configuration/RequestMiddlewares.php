<?php

return [
    'backend' => [
        'thieleundklose/autotranslate/site-glossary-selection' => [
            'target' => \ThieleUndKlose\Autotranslate\Middleware\SiteGlossarySelection::class,
            'after' => ['typo3/cms-backend/site-resolver'],
        ],
    ],
];
