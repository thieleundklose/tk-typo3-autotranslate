<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'Autotranslate content with DeepL',
    'description' => 'This extension provides automatic translation of pages and content elements via DeepL API.',
    'category' => 'be',
    'author' => 'Mike Zimmer',
    'author_company' => 'Thiele & Klose GmbH',
    'author_email' => 'typo3@thieleundklose.de',
    'state' => 'stable',
    'version' => (static function (): string {
        $manifest = json_decode(file_get_contents(__DIR__ . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $version = $manifest['extra']['typo3/cms']['version'] ?? null;
        if (!is_string($version) || $version === '') {
            throw new \RuntimeException('Missing extension version in composer.json.');
        }

        return $version;
    })(),
    'constraints' => [
        'depends' => [
            'typo3' => '12.4.0-14.9.99',
            'php' => '8.1.0-8.6.99',
        ],
        'conflicts' => [],
        'suggests' => [
            'news' => '11.0.0-14.99.99',
            'deepltranslate_glossary' => '5.0.0-6.99.99',
        ],
    ],
    'autoload' => [
        'psr-4' => [
            'ThieleUndKlose\\Autotranslate\\' => 'Classes/',
            'DeepL\\' => 'Resources/Vendor/Deeplcom/DeeplPhp/src/',
            'Http\\Discovery\\' => 'Resources/Vendor/php-http/discovery/src/',
            'Http\\Message\\' => 'Resources/Vendor/php-http/multipart-stream-builder/src/',
        ],
	],
];
