<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\UserFunction\FormEngine;

use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use ThieleUndKlose\Autotranslate\Translation\TerminologyResolver;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Imaging\IconRegistry;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Localization\Locales;
use TYPO3\CMS\Core\Site\SiteFinder;

final class GlossaryLanguageItems
{
    private const SYSTEM_LOCALE_ALIASES = ['default' => 'en', 'ch' => 'zh-cn'];

    private const DEFAULT_TERRITORIES = [
        'af' => 'za', 'ar' => 'sa', 'be' => 'by', 'bn' => 'bd', 'bs' => 'ba', 'ca' => 'es', 'cs' => 'cz',
        'da' => 'dk', 'el' => 'gr', 'en' => 'gb', 'et' => 'ee', 'eu' => 'es', 'fa' => 'ir', 'ga' => 'ie',
        'he' => 'il', 'hi' => 'in', 'hy' => 'am', 'ja' => 'jp', 'ka' => 'ge', 'ko' => 'kr', 'ms' => 'my',
        'nb' => 'no', 'nn' => 'no', 'sl' => 'si', 'sq' => 'al', 'sr' => 'rs', 'sv' => 'se', 'uk' => 'ua',
        'ur' => 'pk', 'vi' => 'vn', 'zh' => 'cn',
    ];

    private SiteFinder $sites;
    private Locales $locales;
    private IconRegistry $icons;
    private TerminologyRepository $glossaries;

    public function __construct(SiteFinder $sites, Locales $locales, IconRegistry $icons, TerminologyRepository $glossaries)
    {
        $this->sites = $sites;
        $this->locales = $locales;
        $this->icons = $icons;
        $this->glossaries = $glossaries;
    }

    public function itemsProcFunc(array &$parameters): void
    {
        $row = $parameters['row'];
        $uid = is_numeric($row['uid'] ?? '') ? (int)$row['uid'] : 0;
        $pid = (int)($parameters['effectivePid'] ?? $row['pid'] ?? 0);
        if ($pid < 0) {
            $pid = (int)($this->glossaries->find(-$pid)['pid'] ?? 0);
        }
        $localSite = null;
        if ($pid > 0) {
            try {
                $localSite = $this->sites->getSiteByPageId($pid)->getIdentifier();
            } catch (SiteNotFoundException $error) {
                // Central storage folders do not require a site.
            }
        }

        $other = [];
        foreach ($this->locales->getLanguages() as $key => $label) {
            $code = self::SYSTEM_LOCALE_ALIASES[$key] ?? TerminologyResolver::language($key);
            $other[$code] = [$label, $this->flag($code)];
        }

        $used = [];
        foreach ($this->sites->getAllSites() as $site) {
            $globalIds = TerminologyRepository::glossaryIds($site->getConfiguration()['autotranslateGlobalGlossaries'] ?? null);
            $belongsToTree = $site->getIdentifier() === $localSite || in_array($uid, $globalIds, true);
            foreach ($site->getAllLanguages() as $language) {
                $code = TerminologyResolver::siteLocale($language);
                if ($code === '') {
                    continue;
                }
                $item = [$language->getTitle(), $this->flag($code, $language->getFlagIdentifier())];
                if ($belongsToTree && $language->enabled()) {
                    if ($site->getIdentifier() === $localSite || !isset($used[$code])) {
                        $used[$code] = $item;
                    }
                } else {
                    $other[$code] = $item;
                }
            }
        }

        $field = $parameters['field'] ?? 'source_language';
        $value = $row[$field] ?? '';
        $stored = (string)(is_array($value) ? (reset($value) ?: '') : $value);
        $storedCode = TerminologyResolver::language($stored);
        if ($stored !== '' && !isset($used[$storedCode]) && !isset($other[$storedCode])) {
            $other[$storedCode] = [$storedCode, $this->flag($storedCode)];
        }

        $legacy = (new Typo3Version())->getMajorVersion() < 12;
        foreach (['siteLanguages' => $used, 'otherLanguages' => array_diff_key($other, $used)] as $group => $items) {
            uasort($items, static fn (array $a, array $b): int => strnatcasecmp($a[0], $b[0]));
            foreach ($items as $code => [$name, $flag]) {
                $label = $name === $code ? $name : sprintf('%s (%s)', $name, $code);
                $value = $code === $storedCode ? $stored : $code;
                $parameters['items'][] = $legacy ? [$label, $value, $flag, $group] : [
                    'label' => $label,
                    'value' => $value,
                    'icon' => $flag,
                    'group' => $group,
                ];
            }
        }
    }

    private function flag(string $code, string $preferred = ''): string
    {
        if ($preferred !== '' && $preferred !== 'flags-multiple' && $this->icons->isRegistered($preferred)) {
            return $preferred;
        }
        $parts = explode('-', $code);
        $base = array_shift($parts);
        $territory = self::DEFAULT_TERRITORIES[$base] ?? $base;
        foreach ($parts as $part) {
            if (preg_match('/^[a-z]{2}$/D', $part)) {
                $territory = $part;
                break;
            }
        }
        $icon = 'flags-' . $territory;
        return $this->icons->isRegistered($icon) ? $icon : 'flags-multiple';
    }
}
