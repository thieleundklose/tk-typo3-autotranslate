<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Hooks;

use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;
use ThieleUndKlose\Autotranslate\Utility\TranslationHelper;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class GlossaryDataHandler
{
    /** @var array<int, \WeakReference> */
    private static array $commandHooks = [];
    private ?int $commandHandlerId = null;
    private ?LockingStrategyInterface $recordChangeLock = null;
    private array $pendingWrites = [];

    public function __destruct()
    {
        if ($this->commandHandlerId !== null) {
            unset(self::$commandHooks[$this->commandHandlerId]);
        }
        $this->releaseRecordChange();
    }

    /** @param int|string $id */
    public function processDatamap_postProcessFieldArray(string $status, string $table, $id, array &$fields, DataHandler $handler): void
    {
        if ($table === TerminologyRepository::GLOSSARY && $status === 'update') {
            $this->prepareGlossaryRecordUpdate((int)$id, $fields, $handler);
            return;
        }
        $field = TerminologyRepository::PAGE_RELATION;
        if ($table !== 'pages' || !isset($fields[$field]) || (int)$handler->BE_USER->workspace !== 0) {
            return;
        }
        $newPage = $status === 'new';
        $ids = TerminologyRepository::glossaryIds($fields[$field]);
        $pageId = $newPage ? (int)($fields['pid'] ?? 0) : (int)$id;
        $glossaries = GeneralUtility::makeInstance(ManagedGlossaryService::class);
        $lock = null;
        try {
            $lock = $this->recordChangeLock ?? $glossaries->acquirePublicationLock();
            $current = $newPage ? [] : (BackendUtility::getRecord($table, $id, '*', '', false) ?? []);
            if ((int)($fields['sys_language_uid'] ?? $current['sys_language_uid'] ?? 0) > 0
                || $ids === TerminologyRepository::glossaryIds($current[$field] ?? null)) {
                return;
            }
            if ($lock === $this->recordChangeLock) {
                TranslationHelper::clearRuntimeRootlines();
            }
            $glossaries->preparePageGlossaryChange($pageId, $ids, $newPage);
            $this->recordChangeLock = $lock;
            $this->pendingWrites[$table . ':' . $id] = true;
        } catch (\RuntimeException | \JsonException $error) {
            unset($fields[$field]);
            $handler->log($table, $newPage ? 0 : $pageId, 2, null, 1, $error->getMessage());
        } finally {
            if ($lock !== null && $lock !== $this->recordChangeLock) {
                $lock->release();
            }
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
    }

    private function prepareGlossaryRecordUpdate(int $id, array &$fields, DataHandler $handler): void
    {
        $current = BackendUtility::getRecord(TerminologyRepository::GLOSSARY, $id, '*', '', false);
        if ($current === null) {
            return;
        }
        $changes = [];
        foreach (['hidden', 'is_global', 'pid', 'deleted'] as $field) {
            if (isset($fields[$field]) && (int)$fields[$field] !== (int)$current[$field]) {
                $changes[$field] = (int)$fields[$field];
            }
        }
        if ($changes === []) {
            return;
        }
        if ($this->allowChange($handler, $current, $changes, true)) {
            $this->pendingWrites[TerminologyRepository::GLOSSARY . ':' . $id] = true;
        } else {
            foreach (array_keys($changes) as $field) {
                unset($fields[$field]);
            }
        }
    }

    public function processCmdmap_beforeStart(DataHandler $handler): void
    {
        // Core creates a separate hook instance for delete callbacks.
        $this->commandHandlerId = spl_object_id($handler);
        self::$commandHooks[$this->commandHandlerId] = \WeakReference::create($this);
    }

    /** @param int|string $id */
    public function processCmdmap(string $command, string $table, $id, $value, bool &$processed, DataHandler $handler): void
    {
        if ($processed) {
            return;
        }
        if ($table === 'pages' && $command === 'undelete') {
            $processed = !$this->allowPageRestoration($handler, (int)$id);
            return;
        }
        if ($table !== TerminologyRepository::GLOSSARY || !in_array($command, ['move', 'undelete'], true)) {
            return;
        }
        $current = BackendUtility::getRecord($table, $id, '*', '', false);
        if ($current === null) {
            return;
        }
        // Each command sees the earlier moves and restorations already committed by DataHandler.
        if ($command === 'undelete') {
            $processed = !$this->allowChange($handler, $current, ['deleted' => 0], true);
            return;
        }
        $destination = (int)(is_array($value) ? ($value['target'] ?? 0) : $value);
        $processed = !$this->allowChange($handler, $current, ['pid' => $destination], true);
    }

    /** @param int|string $id */
    public function processCmdmap_postProcess(string $command, string $table, $id): void
    {
        $this->releaseRecordChange();
    }

    /** @param int|string $id */
    public function processDatamap_afterDatabaseOperations(string $status, string $table, $id): void
    {
        unset($this->pendingWrites[$table . ':' . $id]);
        if ($this->pendingWrites === []) {
            $this->releaseRecordChange();
        }
    }

    public function processDatamap_afterAllOperations(): void
    {
        $this->releaseRecordChange();
    }

    private function releaseRecordChange(): void
    {
        if ($this->recordChangeLock !== null) {
            $this->recordChangeLock->release();
            $this->recordChangeLock = null;
        }
    }

    /** @param int|string $id */
    public function processCmdmap_deleteAction(string $table, $id, array $record, bool &$processed, DataHandler $handler): void
    {
        if ($processed || ($table !== TerminologyRepository::GLOSSARY && $table !== 'pages')) {
            return;
        }
        $commandHook = self::$commandHooks[spl_object_id($handler)] ?? null;
        $owner = $commandHook !== null ? $commandHook->get() : null;
        $hook = $owner ?? $this;
        if ($table === TerminologyRepository::GLOSSARY) {
            $processed = !$hook->allowChange($handler, $record, ['deleted' => 1], $owner !== null);
        } elseif ((int)$handler->BE_USER->workspace === 0
            && (int)$record['sys_language_uid'] <= 0
            && $handler->BE_USER->doesUserHaveAccess($record, Permission::PAGE_DELETE)) {
            $processed = !$hook->allowPageDeletion($handler, (int)$id, $owner !== null);
        }
    }

    private function allowPageDeletion(DataHandler $handler, int $pageId, bool $holdUntilWrite): bool
    {
        $glossaries = GeneralUtility::makeInstance(ManagedGlossaryService::class);
        $lock = null;
        try {
            $lock = $this->recordChangeLock ?? $glossaries->acquirePublicationLock();
            if ($lock === $this->recordChangeLock) {
                TranslationHelper::clearRuntimeRootlines();
            }
            $glossaries->preparePageDeletion($handler->BE_USER, $pageId);
            if ($holdUntilWrite) {
                $this->recordChangeLock = $lock;
            }
            return true;
        } catch (\RuntimeException | \JsonException $error) {
            $handler->log('pages', $pageId, 2, null, 1, $error->getMessage());
            return false;
        } finally {
            if ($lock !== null && $lock !== $this->recordChangeLock) {
                $lock->release();
            }
        }
    }

    private function allowPageRestoration(DataHandler $handler, int $pageId): bool
    {
        $user = $handler->BE_USER;
        if ((int)$user->workspace !== 0 || !$user->check('tables_modify', 'pages')) {
            return true;
        }
        $glossaries = GeneralUtility::makeInstance(ManagedGlossaryService::class);
        $lock = null;
        try {
            $lock = $glossaries->acquirePublicationLock();
            $page = BackendUtility::getRecord('pages', $pageId, '*', '', false);
            if (empty($page['deleted']) || (int)$page['sys_language_uid'] > 0 || !empty($page['t3ver_wsid'])) {
                return true;
            }
            $legacy = (new Typo3Version())->getMajorVersion() < 13;
            if (!$user->recordEditAccessInternals('pages', $page, false, $legacy ? true : null)
                || (!$legacy && (int)$page['pid'] > 0 && !$handler->checkRecordInsertAccess('pages', (int)$page['pid']))) {
                return true;
            }
            $glossaries->preparePageRestoration($page);
            $this->recordChangeLock = $lock;
            return true;
        } catch (\RuntimeException | \JsonException $error) {
            $handler->log('pages', $pageId, 2, null, 1, $error->getMessage());
            return false;
        } finally {
            if ($lock !== null && $lock !== $this->recordChangeLock) {
                $lock->release();
            }
        }
    }

    private function allowChange(DataHandler $handler, array $current, array $changes, bool $holdUntilWrite = false): bool
    {
        $table = TerminologyRepository::GLOSSARY;
        $id = (int)$current['uid'];
        $glossaries = GeneralUtility::makeInstance(ManagedGlossaryService::class);
        $lock = null;
        try {
            $lock = $this->recordChangeLock ?? $glossaries->acquirePublicationLock();
            if ($lock === $this->recordChangeLock) {
                TranslationHelper::clearRuntimeRootlines();
            }
            $current = BackendUtility::getRecord($table, $id, '*', '', false) ?? $current;
            if (($changes['pid'] ?? 0) < 0) {
                // A relative move uses the target record's current parent.
                $anchor = BackendUtility::getRecord($table, -$changes['pid'], 'pid');
                if ($anchor === null) {
                    throw new \RuntimeException('The destination glossary no longer exists.');
                }
                $changes['pid'] = (int)$anchor['pid'];
            }
            $proposed = $changes + $current;
            try {
                $glossaries->assertPublishedGlossaryChange($handler->BE_USER, $current, $proposed);
            } catch (\RuntimeException | \JsonException $error) {
                $message = isset($GLOBALS['LANG'])
                    ? $GLOBALS['LANG']->sL('LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf:permissions.publishedRecord')
                    : 'Changing a published glossary requires publication rights for all affected sites and pages.';
                $handler->log($table, $id, 2, null, 1, $message);
                return false;
            }
            $glossaries->preparePublishedGlossaryChange($current, $proposed);
            if ($holdUntilWrite) {
                $this->recordChangeLock = $lock;
            }
            return true;
        } catch (\RuntimeException | \JsonException $error) {
            $handler->log($table, $id, 2, null, 1, $error->getMessage());
            return false;
        } finally {
            if ($lock !== null && $lock !== $this->recordChangeLock) {
                $lock->release();
            }
        }
    }
}
