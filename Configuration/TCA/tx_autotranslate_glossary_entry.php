<?php

$requiredInput = (new \TYPO3\CMS\Core\Information\Typo3Version())->getMajorVersion() < 12
    ? ['type' => 'input', 'eval' => 'trim,required']
    : ['type' => 'input', 'eval' => 'trim', 'required' => true];

return [
    'ctrl' => [
        'title' => 'AutoTranslate glossary entry',
        'label' => 'source_term',
        'typeicon_classes' => ['default' => 'mimetypes-x-content-text'],
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'enablecolumns' => ['disabled' => 'hidden'],
        'hideTable' => true,
        'security' => ['ignorePageTypeRestriction' => true],
    ],
    'types' => ['1' => ['showitem' => 'source_term, target_term, hidden, source_language, target_language']],
    'columns' => [
        'glossary' => ['config' => ['type' => 'passthrough']],
        'source_term' => ['label' => 'Source term', 'config' => $requiredInput],
        'target_term' => ['label' => 'Target term', 'config' => $requiredInput],
        'hidden' => ['label' => 'Hide entry', 'config' => ['type' => 'check']],
        'source_language' => [
            'label' => 'Previous source language',
            'displayCond' => 'FIELD:source_language:REQ:true',
            'config' => ['type' => 'none'],
        ],
        'target_language' => [
            'label' => 'Previous target language',
            'displayCond' => 'FIELD:target_language:REQ:true',
            'config' => ['type' => 'none'],
        ],
    ],
];
