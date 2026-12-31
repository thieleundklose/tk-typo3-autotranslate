<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Hooks;

use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;
use ThieleUndKlose\Autotranslate\Utility\TranslationHelper;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class GlossaryPageMove implements SingletonInterface
{
    /** @var array<int, LockingStrategyInterface> */
    private array $locks = [];

    public function __destruct()
    {
        foreach ($this->locks as $lock) {
            $lock->release();
        }
    }

    /** This Core hook runs after the move permission checks. */
    public function moveRecord(string $table, $id, $destination, array $original, array $record, $resolvedPid, bool &$processed, DataHandler $handler): void
    {
        if ($processed || $table !== 'pages' || (int)$handler->BE_USER->workspace !== 0) {
            return;
        }
        $page = BackendUtility::getRecord($table, $id);
        if ($page === null || (int)$page['sys_language_uid'] > 0) {
            return;
        }
        try {
            $this->locks[(int)$id] = GeneralUtility::makeInstance(ManagedGlossaryService::class)
                ->beginPageMove($handler->BE_USER, (int)$id, (int)$original['pid'], (int)$resolvedPid, (int)$destination);
        } catch (\RuntimeException | \JsonException $error) {
            $handler->log($table, (int)$id, 2, null, 1, $error->getMessage());
            $processed = true;
        }
    }

    public function moveRecord_firstElementPostProcess(string $table, $id): void
    {
        $this->finish($table, (int)$id);
    }

    public function moveRecord_afterAnotherElementPostProcess(string $table, $id): void
    {
        $this->finish($table, (int)$id);
    }

    public function processCmdmap_postProcess(string $command, string $table, $id): void
    {
        if ($command === 'move') {
            // A later hook can stop the move before Core calls its move post-processing hooks.
            $this->finish($table, (int)$id);
        }
    }

    private function finish(string $table, int $id): void
    {
        if ($table !== 'pages' || !isset($this->locks[$id])) {
            return;
        }
        try {
            // The tag covers descendant rootlines too.
            GeneralUtility::makeInstance(CacheManager::class)->getCache('rootline')->flushByTag('pageId_' . $id);
            TranslationHelper::clearRuntimeRootlines();
        } finally {
            $this->locks[$id]->release();
            unset($this->locks[$id]);
        }
    }
}
