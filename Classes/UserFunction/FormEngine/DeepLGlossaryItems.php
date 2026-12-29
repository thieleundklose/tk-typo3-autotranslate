<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\UserFunction\FormEngine;

use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderFactory;
use ThieleUndKlose\Autotranslate\Utility\TranslationHelper;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class DeepLGlossaryItems
{
    /** @var array<string, array> */
    private array $available = [];

    public function itemsProcFunc(array &$parameters): void
    {
        $row = $parameters['row'];
        $languageId = $row['languageId'] ?? 0;
        if ((int)(is_array($languageId) ? reset($languageId) : $languageId) <= 0) {
            return;
        }

        $target = $row['deeplTargetLang'] ?? '';
        $target = is_array($target) ? (reset($target) ?: '') : $target;
        $options = TranslationProviderFactory::usesCustomProvider() ? [] : $this->matchingGlossaries($parameters, (string)$target);
        $labels = [];
        foreach ($options as $id => $glossary) {
            $labels[$id] = sprintf('%s (%s)', $glossary['name'] ?? $id, $id);
        }
        natcasesort($labels);

        $selected = DeepLTerminologyStore::selectedIds($row[DeepLTerminologyStore::SITE_LANGUAGE_FIELD] ?? null);
        foreach ($selected as $id) {
            $labels[$id] = $labels[$id] ?? $id . ' · ' . $GLOBALS['LANG']->sL(
                'LLL:EXT:autotranslate/Resources/Private/Language/locallang_glossary.xlf:siteSelection.unavailable'
            );
        }

        $legacy = (new Typo3Version())->getMajorVersion() < 12;
        foreach ($labels as $id => $label) {
            $parameters['items'][] = $legacy ? [$label, (string)$id] : ['label' => $label, 'value' => (string)$id];
        }
    }

    private function matchingGlossaries(array $parameters, string $target): array
    {
        if ($target === '') {
            return [];
        }

        $site = $parameters['site'] ?? null;
        if (!$site instanceof Site) {
            $identifier = $parameters['config']['siteIdentifier'] ?? '';
            $root = $parameters['inlineTopMostParentUid'] ?? $parameters['inlineParentUid'] ?? $parameters['row']['pid'] ?? 0;
            try {
                $site = $identifier !== ''
                    ? GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($identifier)
                    : SiteLanguageGlossaryData::siteByRootPage($root);
            } catch (SiteNotFoundException $error) {
                return [];
            }
        }

        $source = '';
        foreach ($site->getConfiguration()['languages'] ?? [] as $language) {
            if ((int)$language['languageId'] === 0) {
                $source = $language['deeplSourceLang'] ?? '';
                break;
            }
        }
        $apiKey = TranslationHelper::apiKey($site->getRootPageId())['key'];
        if ($source === '' || !$apiKey) {
            return [];
        }
        $cacheKey = hash('sha256', serialize([$apiKey, $source, $target]));
        if (!isset($this->available[$cacheKey])) {
            try {
                $this->available[$cacheKey] = GeneralUtility::makeInstance(DeepLTerminologyStore::class)
                    ->glossariesForPair($apiKey, $source, $target);
            } catch (\RuntimeException | \JsonException $error) {
                $this->available[$cacheKey] = [];
            }
        }
        return $this->available[$cacheKey];
    }
}
