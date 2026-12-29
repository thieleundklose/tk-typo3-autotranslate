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

    public function processCmdmap_beforeStart(DataHandler $handler): void
    {
        $table = TerminologyRepository::GLOSSARY;
        foreach ($handler->cmdmap[$table] ?? [] as $id => $commands) {
            if (!is_array($commands) || (!isset($commands['move']) && !isset($commands['undelete']))) {
                continue;
            }
            $current = BackendUtility::getRecord($table, $id, '*', '', false);
            if ($current === null || empty($current['published_terms']) || $current['published_terms'] === '[]') {
                continue;
            }
            if (isset($commands['move'])) {
                $target = $commands['move'];
                $destination = (int)(is_array($target) ? ($target['target'] ?? 0) : $target);
                $destination = $destination < 0 ? $handler->getPID($table, -$destination) : $destination;
                if ($destination === false) {
                    unset($handler->cmdmap[$table][$id]['move']);
                } elseif (!$this->allowChange($handler, $current, ['pid' => (int)$destination] + $current)) {
                    unset($handler->cmdmap[$table][$id]['move']);
                }
            }
            if (isset($commands['undelete']) && !$this->allowChange($handler, $current, ['deleted' => 0] + $current)) {
                unset($handler->cmdmap[$table][$id]['undelete']);
            }
        }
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
