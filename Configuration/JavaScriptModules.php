<?php
// used since TYPO3 v13
return [
    'dependencies' => [
        'backend',
        'core',
    ],
    'tags' => ['backend.contextmenu'],
    'imports' => [
        '@thieleundklose/autotranslate/' => 'EXT:autotranslate/Resources/Public/JavaScript/',
    ],
];
