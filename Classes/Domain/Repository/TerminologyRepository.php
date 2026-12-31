<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Domain\Repository;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class TerminologyRepository
{
    public const GLOSSARY = 'tx_autotranslate_glossary';
    public const ENTRY = 'tx_autotranslate_glossary_entry';
    public const PAGE_RELATION = 'autotranslate_glossaries';

    private ConnectionPool $pool;

    public function __construct(ConnectionPool $pool)
    {
        $this->pool = $pool;
    }

    public function find(int $uid): ?array
    {
        return $this->glossaries([], [$uid])[$uid] ?? null;
    }

    /** @param string|int|array|null $value */
    public static function glossaryIds($value): array
    {
        $values = is_array($value) ? $value : explode(',', (string)$value);
        $ids = [];
        foreach ($values as $entry) {
            if (is_scalar($entry) && preg_match('/^(?:tx_autotranslate_glossary_)?([1-9][0-9]*)$/D', trim((string)$entry), $match)) {
                $ids[] = (int)$match[1];
            }
        }
        return array_values(array_unique($ids));
    }

    /** @return array<int, array> */
    public function glossaries(array $pageIds, array $glossaryIds = [], bool $includeHidden = false): array
    {
        $query = $this->pool->getQueryBuilderForTable(self::GLOSSARY);
        if ($includeHidden) {
            $query->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        }
        $conditions = [];
        if ($pageIds !== []) {
            $conditions[] = $query->expr()->in('pid', $query->createNamedParameter($pageIds, Connection::PARAM_INT_ARRAY));
        }
        if ($glossaryIds !== []) {
            $conditions[] = $query->expr()->in('uid', $query->createNamedParameter($glossaryIds, Connection::PARAM_INT_ARRAY));
        }
        if ($conditions === []) {
            return [];
        }
        $rows = $query->select('*')->from(self::GLOSSARY)
            ->where($query->expr()->or(...$conditions))->orderBy('uid')->executeQuery()->fetchAllAssociative();
        return array_column($rows, null, 'uid');
    }

    public function entries(int $glossaryId, bool $includeHidden = false): array
    {
        $query = $this->pool->getQueryBuilderForTable(self::ENTRY);
        if ($includeHidden) {
            $query->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        }
        return $query->select('*')->from(self::ENTRY)
            ->where($query->expr()->eq('glossary', $query->createNamedParameter($glossaryId, Connection::PARAM_INT)))
            ->orderBy('uid')->executeQuery()->fetchAllAssociative();
    }

    /** @return list<int> Pages where the inherited terminology can change. */
    public function scopePages(): array
    {
        $glossaries = $this->pool->getQueryBuilderForTable(self::GLOSSARY);
        $localPages = $glossaries->select('pid')->distinct()->from(self::GLOSSARY)
            ->where($glossaries->expr()->eq('is_global', $glossaries->createNamedParameter(0, Connection::PARAM_INT)))
            ->executeQuery()->fetchFirstColumn();
        $pages = $this->pool->getQueryBuilderForTable('pages');
        $pages->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $references = $pages->select('uid')->from('pages')
            ->where($pages->expr()->neq(self::PAGE_RELATION, $pages->createNamedParameter('')))
            ->executeQuery()->fetchFirstColumn();
        return array_values(array_unique(array_map('intval', array_merge($localPages, $references))));
    }

    /** @return iterable<array> Default-language pages, including hidden pages, below the given parent pages. */
    public function childPages(array $parentIds): iterable
    {
        foreach (array_chunk($parentIds, 500) as $ids) {
            $query = $this->pool->getQueryBuilderForTable('pages');
            $query->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
            $result = $query->select('uid', 'pid', 'perms_userid', 'perms_groupid', 'perms_user', 'perms_group', 'perms_everybody')
                ->from('pages')
                ->where(
                    $query->expr()->in('pid', $query->createNamedParameter($ids, Connection::PARAM_INT_ARRAY)),
                    $query->expr()->lte('sys_language_uid', 0)
                )->executeQuery();
            while ($row = $result->fetchAssociative()) {
                yield $row;
            }
        }
    }

    /** @return list<int> */
    public function pagesReferencingGlossary(int $glossaryId): array
    {
        $query = $this->pool->getQueryBuilderForTable('pages');
        $query->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $result = $query->select('uid', self::PAGE_RELATION)->from('pages')
            ->where(
                $query->expr()->neq(self::PAGE_RELATION, $query->createNamedParameter('')),
                $query->expr()->lte('sys_language_uid', 0)
            )->executeQuery();
        $pages = [];
        while ($row = $result->fetchAssociative()) {
            if (in_array($glossaryId, self::glossaryIds($row[self::PAGE_RELATION]), true)) {
                $pages[] = (int)$row['uid'];
            }
        }
        return $pages;
    }

    public function references(array $pageIds): array
    {
        $query = $this->pool->getQueryBuilderForTable('pages');
        $query->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $rows = $query->select('uid', self::PAGE_RELATION)->from('pages')
            ->where($query->expr()->in('uid', $query->createNamedParameter($pageIds, Connection::PARAM_INT_ARRAY)))
            ->executeQuery()->fetchAllAssociative();
        return array_column($rows, self::PAGE_RELATION, 'uid');
    }

    public function publish(int $uid, array $terms, array $inferredLanguagePair = []): void
    {
        $criteria = ['uid' => $uid];
        if ($inferredLanguagePair !== []) {
            $criteria += ['source_language' => '', 'target_language' => ''];
        }
        $updated = $this->pool->getConnectionForTable(self::GLOSSARY)->update(self::GLOSSARY, [
            'published_terms' => json_encode($terms, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ] + $inferredLanguagePair, $criteria);
        if ($inferredLanguagePair !== [] && !$updated) {
            throw new \RuntimeException('The glossary language pair changed during publication. Review the glossary and publish again.');
        }
    }
}
