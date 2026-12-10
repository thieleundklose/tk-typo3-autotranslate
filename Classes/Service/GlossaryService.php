<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Service;

use DeepL\Translator;
use ThieleUndKlose\Autotranslate\Translation\DeepLTranslationProvider;
use ThieleUndKlose\Autotranslate\Translation\GlossaryTranslationProviderInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WebVision\Deepltranslate\Glossary\Domain\Dto\Glossary;

final class GlossaryService
{
    /**
     * Find a glossary using the existing DeepL SDK entry point.
     *
     * @throws \DeepL\DeepLException If the DeepL glossary lookup fails.
     * @throws \TYPO3\CMS\Core\Exception\SiteNotFoundException If the site cannot be resolved.
     * @throws \Doctrine\DBAL\Exception
     */
    public function getGlossary(string $sourceLanguage, string $targetLanguage, int $pageId, Translator $translator): ?Glossary
    {
        return $this->getGlossaryForProvider($sourceLanguage, $targetLanguage, $pageId, new DeepLTranslationProvider($translator));
    }

    /**
     * Find a WebVision glossary for the page's site and language pair whose ID
     * is available from the translation provider.
     *
     * @throws \DeepL\DeepLException If the DeepL glossary lookup fails.
     * @throws \TYPO3\CMS\Core\Exception\SiteNotFoundException If the site cannot be resolved.
     * @throws \Doctrine\DBAL\Exception
     */
    public function getGlossaryForProvider(
        string $sourceLanguage,
        string $targetLanguage,
        int $pageId,
        GlossaryTranslationProviderInterface $provider
    ): ?Glossary {
        // Local rows can outlive remote glossaries.
        $glossaryIds = $provider->getGlossaryIds();

        if (empty($glossaryIds)) {
            return null;
        }

        $db = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('pages');

        $result = $db
            ->select('uid')
            ->from('pages')
            ->where(
                $db->expr()->eq(
                    'doktype',
                    $db->createNamedParameter(
                        PageRepository::DOKTYPE_SYSFOLDER,
                        Connection::PARAM_INT
                    )
                ),
                $db->expr()->eq('module', $db->createNamedParameter('glossary'))
            )->executeQuery();

        $rows = $result->fetchAllAssociative();
        if (count($rows) === 0) {
            return null;
        }

        $rootPage = $this->findRootPageId($pageId);

        $ids = [];
        foreach ($rows as $row) {
            $glossaryRootPageID = $this->findRootPageId($row['uid']);

            if ($glossaryRootPageID !== $rootPage) {
                continue;
            }

            $ids[] = $row['uid'];
        }

        if (empty($ids)) {
            return null;
        }

        $db = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_deepltranslate_glossary');

        $pidConstraint = $db->expr()->in('pid', $ids);

        // deepltranslate-glossary stores source_lang lowercase and target_lang without regional variants.
        $normalizedSourceLang = strtolower($sourceLanguage);
        $normalizedTargetLang = strtolower(strlen($targetLanguage) > 2 ? substr($targetLanguage, 0, 2) : $targetLanguage);

        $where = $db->expr()->and(
            $db->expr()->eq('source_lang', $db->createNamedParameter($normalizedSourceLang)),
            $db->expr()->eq('target_lang', $db->createNamedParameter($normalizedTargetLang)),
            $db->expr()->in('glossary_id', $db->createNamedParameter($glossaryIds, Connection::PARAM_STR_ARRAY)),
            $pidConstraint
        );

        $statement = $db
            ->select(
                'uid',
                'glossary_id',
                'glossary_name',
                'glossary_lastsync',
                'glossary_ready',
            )
            ->from('tx_deepltranslate_glossary')
            ->where($where)
            ->setMaxResults(1);
        $result = $statement->executeQuery()->fetchAssociative();
        return $result ? Glossary::fromDatabase($result) : null;
    }

    private function findRootPageId(int $pageId): int
    {
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($pageId);
        return $site->getRootPageId();
    }
}
