<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Hooks;

use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class GlossaryDataHandler
{
    /** @param int|string $id */
    public function processDatamap_postProcessFieldArray(string $status, string $table, $id, array &$fields, DataHandler $handler): void
    {
        $field = TerminologyRepository::PAGE_RELATION;
        if ($table !== 'pages' || !isset($fields[$field]) || (int)$handler->BE_USER->workspace !== 0) {
            return;
        }
        $newPage = $status === 'new';
        $current = $newPage ? [] : (BackendUtility::getRecord($table, $id, '*', '', false) ?? []);
        $ids = TerminologyRepository::glossaryIds($fields[$field]);
        if ((int)($fields['sys_language_uid'] ?? $current['sys_language_uid'] ?? 0) > 0
            || $ids === TerminologyRepository::glossaryIds($current[$field] ?? null)) {
            return;
        }
        $pageId = $newPage ? (int)($fields['pid'] ?? 0) : (int)$id;
        try {
            GeneralUtility::makeInstance(ManagedGlossaryService::class)->preparePageGlossaryChange($pageId, $ids, $newPage);
        } catch (\RuntimeException | \JsonException $error) {
            unset($fields[$field]);
            $handler->log($table, $newPage ? 0 : $pageId, 2, null, 1, $error->getMessage());
        }
    }

    /** @param int|string $id */
    public function processDatamap_preProcessFieldArray(array &$fields, string $table, $id, DataHandler $handler): void
    {
        if ($table !== TerminologyRepository::GLOSSARY) {
            return;
        }
        // Only the publication service writes the live snapshot. Copies start as drafts.
        unset($fields['published_terms']);
        if (!is_numeric($id)) {
            return;
        }
        $current = BackendUtility::getRecord($table, $id, '*', '', false);
        if ($current === null) {
            return;
        }
        $changes = [];
        foreach (['hidden', 'is_global', 'pid', 'deleted'] as $field) {
            if (isset($fields[$field]) && (int)$fields[$field] !== (int)$current[$field]) {
                $changes[$field] = (int)$fields[$field];
            }
        }
        if ($changes !== [] && !$this->allowChange($handler, $current, $changes + $current)) {
            foreach (array_keys($changes) as $field) {
                unset($fields[$field]);
            }
        }
    }

    /** @param int|string $id */
    public function processCmdmap(string $command, string $table, $id, $value, bool &$processed, DataHandler $handler): void
    {
        if (!$processed && $table === 'pages' && $command === 'move' && (int)$handler->BE_USER->workspace === 0) {
            $page = BackendUtility::getRecord($table, $id);
            if ($page === null || (int)$page['sys_language_uid'] > 0) {
                return;
            }
            $destination = (int)(is_array($value) ? ($value['target'] ?? 0) : $value);
            $destination = $destination < 0 ? $handler->getPID($table, -$destination) : $destination;
            if ($destination === false) {
                return;
            }
            try {
                GeneralUtility::makeInstance(ManagedGlossaryService::class)->preparePageMove((int)$id, (int)$destination);
            } catch (\RuntimeException | \JsonException $error) {
                $handler->log($table, (int)$id, 2, null, 1, $error->getMessage());
                $processed = true;
            }
            return;
        }
        if ($processed || $table !== TerminologyRepository::GLOSSARY || !in_array($command, ['move', 'undelete'], true)) {
            return;
        }
        $current = BackendUtility::getRecord($table, $id, '*', '', false);
        if ($current === null || empty($current['published_terms']) || $current['published_terms'] === '[]') {
            return;
        }
        // Each command sees the earlier moves and restorations already committed by DataHandler.
        if ($command === 'undelete') {
            $processed = !$this->allowChange($handler, $current, ['deleted' => 0] + $current);
            return;
        }
        $destination = (int)(is_array($value) ? ($value['target'] ?? 0) : $value);
        $destination = $destination < 0 ? $handler->getPID($table, -$destination) : $destination;
        $processed = $destination === false || !$this->allowChange($handler, $current, ['pid' => (int)$destination] + $current);
    }

    /** @param int|string $id */
    public function processCmdmap_deleteAction(string $table, $id, array $record, bool &$processed, DataHandler $handler): void
    {
        if ($table === TerminologyRepository::GLOSSARY && !$this->allowChange($handler, $record, ['deleted' => 1] + $record)) {
            $processed = true;
        }
    }

    private function allowChange(DataHandler $handler, array $current, array $proposed): bool
    {
        $glossaries = GeneralUtility::makeInstance(ManagedGlossaryService::class);
        try {
            $glossaries->assertPublishedGlossaryChange($handler->BE_USER, $current, $proposed);
        } catch (\RuntimeException | \JsonException $error) {
            $message = isset($GLOBALS['LANG'])
                ? $GLOBALS['LANG']->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf:permissions.publishedRecord')
                : 'Changing a published glossary requires publication rights for all affected sites and pages.';
            $handler->log(TerminologyRepository::GLOSSARY, (int)$current['uid'], 2, null, 1, $message);
            return false;
        }
        try {
            $glossaries->preparePublishedGlossaryChange($current, $proposed);
            return true;
        } catch (\RuntimeException | \JsonException $error) {
            $handler->log(TerminologyRepository::GLOSSARY, (int)$current['uid'], 2, null, 1, $error->getMessage());
            return false;
        }
    }
}
