<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Service;

use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use ThieleUndKlose\Autotranslate\Translation\TerminologyResolver;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class GlossaryEntryEditor
{
    private TerminologyRepository $repository;
    private LockFactory $lockFactory;

    public function __construct(TerminologyRepository $repository, LockFactory $lockFactory)
    {
        $this->repository = $repository;
        $this->lockFactory = $lockFactory;
    }

    public function draft(array $glossary): array
    {
        $entries = array_column($this->repository->entries((int)$glossary['uid'], true), null, 'uid');
        $pair = TerminologyResolver::languagePair($glossary);
        if (count(TerminologyResolver::legacyPairs($entries)) > 1) {
            throw new \RuntimeException('Separate the existing language pairs in the glossary record before editing terms here.');
        }
        $visible = [];
        foreach ($entries as $entry) {
            if ((int)$entry['pid'] !== (int)$glossary['pid']) {
                throw new \RuntimeException('Check the storage page of the glossary entries in the glossary record.');
            }
            if (empty($entry['hidden'])) {
                $visible[] = $pair + [
                    'source_term' => trim($entry['source_term']),
                    'target_term' => trim($entry['target_term']),
                ];
            }
        }
        $published = json_decode((string)($glossary['published_terms'] ?? ''), true);
        return [
            'entries' => $entries,
            'changed' => is_array($published) && $this->termsChecksum($visible) !== $this->termsChecksum($published),
            'revision' => hash('sha256', serialize([$glossary['uid'], $glossary['pid'], $pair, $entries])),
        ];
    }

    private function termsChecksum(array $terms): string
    {
        $entries = array_map(static fn (array $term): string => serialize([
            $term['source_language'], $term['target_language'], $term['source_term'], $term['target_term'],
        ]), $terms);
        sort($entries, SORT_STRING);
        return hash('sha256', serialize($entries));
    }

    public function save(array $glossary, int $entryId, string $revision, ?array $values): void
    {
        $glossaryId = (int)$glossary['uid'];
        $lock = $this->lockFactory->createLocker('autotranslate-glossary-draft-' . $glossaryId);
        if (!$lock->acquire()) {
            throw new \RuntimeException('Another editor is saving this glossary. Try again.');
        }
        try {
            $current = $this->repository->find($glossaryId);
            if ($current === null || (int)$current['pid'] !== (int)$glossary['pid']) {
                throw new \RuntimeException('The glossary moved or is no longer available.');
            }
            $draft = $this->draft($current);
            if (!hash_equals($draft['revision'], $revision)) {
                throw new \RuntimeException('The glossary changed. Review the current terms before saving again.');
            }
            if (($entryId !== 0 || $values === null) && !isset($draft['entries'][$entryId])) {
                throw new \RuntimeException('Choose an entry from the selected glossary.');
            }
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            $table = TerminologyRepository::ENTRY;
            if ($values === null) {
                $handler->start([], [$table => [$entryId => ['delete' => 1]]]);
                $handler->process_cmdmap();
            } else {
                $existing = $draft['entries'][$entryId] ?? [];
                $term = TerminologyResolver::entry(TerminologyResolver::languagePair($current) + $values + $existing);
                foreach ($draft['entries'] as $entry) {
                    if ((int)$entry['uid'] !== $entryId && trim($entry['source_term']) === $term['source_term']
                        && empty($entry['hidden']) && empty($values['hidden'])
                    ) {
                        throw new \RuntimeException('This source term is already active. Edit the existing entry or hide one of the entries.');
                    }
                }
                $fields = ['hidden' => (int)$values['hidden']];
                if (isset($values['source_term'], $values['target_term'])) {
                    $fields['source_term'] = $term['source_term'];
                    $fields['target_term'] = $term['target_term'];
                }
                if ($entryId === 0) {
                    $fields += ['pid' => (int)$current['pid'], 'glossary' => $glossaryId];
                }
                $handler->start([$table => [($entryId ?: 'NEWterm') => $fields]], []);
                $handler->process_datamap();
                $entryId = $entryId ?: (int)($handler->substNEWwithIDs['NEWterm'] ?? 0);
            }
            $saved = array_column($this->repository->entries($glossaryId, true), null, 'uid')[$entryId] ?? null;
            $success = $values === null
                ? $saved === null
                : $saved !== null && array_diff_assoc($fields, $saved) === [];
            if ($handler->errorLog !== [] || !$success) {
                throw new \RuntimeException('TYPO3 could not save the requested change. Check the current terms and your permissions.');
            }
        } finally {
            $lock->release();
        }
    }
}
