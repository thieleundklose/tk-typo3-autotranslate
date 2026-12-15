<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace ThieleUndKlose\Autotranslate\Utility;

use Doctrine\DBAL\Driver\Exception;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\EndTimeRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\StartTimeRestriction;
use TYPO3\CMS\Core\DataHandling\ReferenceIndexUpdater;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\RootlineUtility;

class Records
{

    /**
     * Get QueryBuilder for given or loaded table
     *
     * @param string $table tablename
     * @return QueryBuilder
     */
    public static function getQueryBuilder(string $table): QueryBuilder
    {

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()
            ->removeByType(HiddenRestriction::class)
            ->removeByType(StartTimeRestriction::class)
            ->removeByType(EndTimeRestriction::class);

        return $queryBuilder;
    }

    /**
     * Get whole record or optional one column from the record.
     *
     * @param string $table
     * @param int $uid
     * @param string|null $column
     * @return mixed|mixed[]|null
     * @throws Exception
     */
    public static function getRecord(string $table, int $uid, ?string $column = null)
    {
        $queryBuilder = self::getQueryBuilder($table);
        $query = $queryBuilder->select('*')
            ->from($table)
            ->where(
                $queryBuilder->expr()->eq(
                    'uid',
                    $queryBuilder->createNamedParameter($uid, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)
                )
            );

        $versionInformation = GeneralUtility::makeInstance(Typo3Version::class);
        if ($versionInformation->getMajorVersion() > 11) {
            $res = $query->executeQuery()->fetchAssociative();
        } else {
            $res = $query->execute()->fetchAssociative();
        }

        if ($res === false) {
            return null;
        }

        if ($column !== null) {
            return $res[$column] ?? null;
        }

        return $res;
    }

    /**
     * Get record translation for a specified language.
     *
     * @param string $table
     * @param int $uid
     * @param int $langUid
     * @param string|null $column
     * @return mixed|mixed[]|null
     * @throws Exception
     */
    public static function getRecordTranslation(string $table, int $uid, int $langUid, ?string $column = null)
    {
        $parentField = $GLOBALS['TCA'][$table]['ctrl']['transOrigPointerField'];
        $queryBuilder = self::getQueryBuilder($table);

        $query = $queryBuilder->select('*')
            ->from($table)
            ->where(
                $queryBuilder->expr()->eq(
                    'sys_language_uid',
                    $queryBuilder->createNamedParameter($langUid, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)
                )
            )
            ->andWhere(
                $queryBuilder->expr()->eq(
                    $parentField,
                    $queryBuilder->createNamedParameter($uid, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)
                )
            );

        $versionInformation = GeneralUtility::makeInstance(Typo3Version::class);
        if ($versionInformation->getMajorVersion() > 11) {
            $res = $query->executeQuery()->fetchAssociative();
        } else {
            $res = $query->execute()->fetchAssociative();
        }

        if ($res === false) {
            return null;
        }

        if ($column !== null) {
            return $res[$column] ?? null;
        }

        return $res;
    }

    /**
     * Get the first record matching equality constraints.
     *
     * @param string $table
     * @param array $constraints
     * @param array $orderBy
     * @return array|null
     * @throws Exception
     */
    public static function getFirstRecordByFields(string $table, array $constraints, array $orderBy = []): ?array
    {
        $queryBuilder = self::getQueryBuilder($table);
        $query = $queryBuilder
            ->select('*')
            ->from($table)
            ->setMaxResults(1);

        foreach ($constraints as $field => $value) {
            $query->andWhere(
                $queryBuilder->expr()->eq(
                    $field,
                    $queryBuilder->createNamedParameter($value)
                )
            );
        }

        foreach ($orderBy as $field => $direction) {
            $query->addOrderBy($field, $direction);
        }

        $versionInformation = GeneralUtility::makeInstance(Typo3Version::class);
        if ($versionInformation->getMajorVersion() > 11) {
            $res = $query->executeQuery()->fetchAssociative();
        } else {
            $res = $query->execute()->fetchAssociative();
        }

        return $res === false ? null : $res;
    }

    /**
     * Update record fields.
     *
     * @param string $table
     * @param int $uid
     * @param array|null $properties
     * @return void
     */
    public static function updateRecord(string $table, int $uid, ?array $properties = null)
    {
        $previousFileReference = $table === 'sys_file_reference' ? self::getRecord($table, $uid) : null;
        $queryBuilder = self::getQueryBuilder($table);
        $update = $queryBuilder
            ->update($table)
            ->where(
                $queryBuilder->expr()->eq(
                    'uid',
                    $queryBuilder->createNamedParameter(
                        $uid,
                        \TYPO3\CMS\Core\Database\Connection::PARAM_INT
                    )
                )
            );

        if ($properties !== null) {
            foreach ($properties as $property => $value) {
                if ($value !== null) {
                    $update->set($property, $value);
                }
            }
        }
        $versionInformation = GeneralUtility::makeInstance(Typo3Version::class);
        if ($versionInformation->getMajorVersion() > 11) {
            $update->executeStatement();
        } else {
            $update->execute();
        }

        if (is_array($previousFileReference)) {
            self::updateFileReferenceIndex($uid, $previousFileReference, $properties ?? []);
        }
    }

    private static function updateFileReferenceIndex(int $uid, array $previous, array $changes): void
    {
        $workspace = (int)($previous['t3ver_wsid'] ?? 0);
        $index = GeneralUtility::makeInstance(ReferenceIndexUpdater::class);
        $index->registerForUpdate('sys_file_reference', $uid, $workspace);

        // A moved reference must disappear from the old owner's index as well.
        $oldOwnerTable = (string)($previous['tablenames'] ?? '');
        $oldOwnerUid = (int)($previous['uid_foreign'] ?? 0);
        $newOwnerTable = (string)($changes['tablenames'] ?? $oldOwnerTable);
        $newOwnerUid = (int)($changes['uid_foreign'] ?? $oldOwnerUid);
        $pageUids = [];
        foreach ([[$oldOwnerTable, $oldOwnerUid], [$newOwnerTable, $newOwnerUid]] as [$table, $ownerUid]) {
            if ($ownerUid > 0 && isset($GLOBALS['TCA'][$table])) {
                $index->registerForUpdate($table, $ownerUid, $workspace);
                if ($table === 'pages') {
                    $pageUids[] = $ownerUid;
                }
            }
        }
        $index->update();
        if ($pageUids !== []) {
            self::invalidatePageRootlines($pageUids);
        }
    }

    private static function invalidatePageRootlines(array $pageUids): void
    {
        $tags = [];
        while ($pageUids !== []) {
            $pageUid = (int)array_pop($pageUids);
            if ($pageUid <= 0 || isset($tags[$pageUid])) {
                continue;
            }

            $tags[$pageUid] = 'pageId_' . $pageUid;
            // Overlaid rootlines can be tagged with the original live or default-language page.
            $page = self::getRecord('pages', $pageUid);
            $pageUids[] = (int)($page['t3ver_oid'] ?? 0);
            $pageUids[] = (int)($page['l10n_parent'] ?? 0);
        }

        $cacheManager = GeneralUtility::makeInstance(CacheManager::class);
        $cacheManager->getCache('rootline')->flushByTags(array_values($tags));
        if (defined(RootlineUtility::class . '::RUNTIME_CACHE_TAG')) {
            $cacheManager->getCache('runtime')->flushByTag(RootlineUtility::RUNTIME_CACHE_TAG);
        } else {
            RootlineUtility::purgeCaches();
        }
    }

    /**
     * Get record fields by table and constraints.
     *
     * @param string $table
     * @param string $fields
     * @param array $constraints
     * @param array $fieldValues Column values for parameterized equality conditions
     * @return array|mixed[]
     * @throws Exception
     */
    public static function getRecords(string $table, string $fields, array $constraints = [], array $fieldValues = []): array
    {
        $queryBuilder = self::getQueryBuilder($table);
        $fieldList = GeneralUtility::trimExplode(',', $fields, true);

        $query = $queryBuilder->select(...$fieldList)
            ->from($table);
        foreach ($constraints as $constraint) {
            $query->andWhere($constraint);
        }

        foreach ($fieldValues as $field => $value) {
            $query->andWhere($queryBuilder->expr()->eq($field, $queryBuilder->createNamedParameter($value)));
        }

        $versionInformation = GeneralUtility::makeInstance(Typo3Version::class);
        if ($versionInformation->getMajorVersion() > 11) {
            return $query->executeQuery()->fetchFirstColumn();
        } else {
            return $query->execute()->fetchFirstColumn();
        }
    }
}
