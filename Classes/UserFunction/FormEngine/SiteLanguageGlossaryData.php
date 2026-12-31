<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\UserFunction\FormEngine;

use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use TYPO3\CMS\Backend\Form\FormDataProviderInterface;
use TYPO3\CMS\Core\Configuration\Processor\Placeholder\EnvPlaceholderProcessor;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class SiteLanguageGlossaryData implements FormDataProviderInterface
{
    public function addData(array $result): array
    {
        $field = DeepLTerminologyStore::SITE_LANGUAGE_FIELD;
        if ($result['tableName'] !== 'site_language' || $result['command'] !== 'edit'
            || ($result['databaseRow'][$field] ?? '') !== '') {
            return $result;
        }

        try {
            $site = self::siteByRootPage($result['inlineTopMostParentUid'] ?? $result['inlineParentUid']);
        } catch (SiteNotFoundException $error) {
            return $result;
        }

        // The core site form only transfers scalar YAML values to the language row.
        $ids = $site->getConfiguration()['languages'][$result['vanillaUid']][$field] ?? null;
        if (is_array($ids)) {
            $result['databaseRow'][$field] = implode(',', DeepLTerminologyStore::selectedIds($ids));
        }
        return $result;
    }

    /** @param int|string|null $rootPageId */
    public static function siteByRootPage($rootPageId, ?SiteFinder $siteFinder = null): Site
    {
        if (is_string($rootPageId) && str_contains($rootPageId, '%env(') && class_exists(EnvPlaceholderProcessor::class)) {
            $rootPageId = GeneralUtility::makeInstance(EnvPlaceholderProcessor::class)->process($rootPageId);
        }
        return ($siteFinder ?? GeneralUtility::makeInstance(SiteFinder::class))->getSiteByRootPageId((int)$rootPageId);
    }
}
