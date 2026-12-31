<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class TerminologyResolver
{
    public static function language(string $code): string
    {
        return strtolower(str_replace('_', '-', preg_split('/[.@]/', trim($code), 2)[0]));
    }

    public static function baseLanguage(string $code): string
    {
        return explode('-', self::language($code), 2)[0];
    }

    public static function siteLocale(SiteLanguage $language): string
    {
        $locale = $language->getLocale();
        $code = self::language(is_string($locale) ? $locale : $locale->getName());
        return in_array($code, ['default', 'c', 'posix'], true) ? 'en' : $code;
    }

    /** @return array{source_language: string, target_language: string} */
    public static function languagePair(array $glossary): array
    {
        $pair = [];
        foreach (['source_language', 'target_language'] as $field) {
            $language = self::language((string)($glossary[$field] ?? ''));
            if (!preg_match('/^[a-z]{2,8}(?:-[a-z0-9]{1,8})*$/D', $language)) {
                throw new \RuntimeException('Select a valid source and target language on the glossary.');
            }
            $pair[$field] = $language;
        }
        return $pair;
    }

    /** @return list<array{source_language: string, target_language: string}> */
    public static function legacyPairs(array $entries): array
    {
        $pairs = [];
        foreach ($entries as $entry) {
            if (!empty($entry['source_language']) && !empty($entry['target_language'])) {
                $pair = self::languagePair($entry);
                $pairs[implode(':', $pair)] = $pair;
            }
        }
        return array_values($pairs);
    }

    /** @return array{source_language: string, target_language: string, source_term: string, target_term: string} */
    public static function entry(array $entry): array
    {
        $result = self::languagePair($entry) + [
            'source_term' => trim((string)$entry['source_term']),
            'target_term' => trim((string)$entry['target_term']),
        ];
        foreach (['source_term', 'target_term'] as $field) {
            if ($result[$field] === '' || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $result[$field]) !== 0) {
                throw new \RuntimeException('Glossary terms must be nonempty and contain no control characters or line breaks.');
            }
        }
        return $result;
    }

    /** @return list<array{source: string, target: string, glossary: int}> */
    public static function merge(array $layers, string $sourceLanguage, string $targetLanguage): array
    {
        $effective = [];
        foreach ($layers as $glossaries) {
            $layer = [];
            foreach ($glossaries as $glossaryId => $terms) {
                foreach ($terms as $term) {
                    $source = self::specificity($term['source_language'], $sourceLanguage);
                    $target = self::specificity($term['target_language'], $targetLanguage);
                    if ($source < 0 || $target < 0) {
                        continue;
                    }
                    $key = 'term:' . $term['source_term'];
                    $rank = $source + $target;
                    if (isset($layer[$key]) && $layer[$key]['rank'] > $rank) {
                        continue;
                    }
                    if (!isset($layer[$key]) || $layer[$key]['rank'] < $rank) {
                        $layer[$key] = ['rank' => $rank, 'values' => []];
                    }
                    $layer[$key]['values'][$term['target_term']] = [
                        'source' => $term['source_term'],
                        'target' => $term['target_term'],
                        'glossary' => (int)$glossaryId,
                    ];
                }
            }
            foreach ($layer as $key => $candidate) {
                $effective[$key] = $candidate['values'];
            }
        }
        ksort($effective, SORT_STRING);
        $result = [];
        foreach ($effective as $values) {
            if (count($values) > 1) {
                $conflicts = array_values($values);
                throw new ConflictingGlossaryEntries(sprintf(
                    'Conflicting glossary entries for "%s" (%s → %s) in glossaries %s.',
                    $conflicts[0]['source'],
                    $sourceLanguage,
                    $targetLanguage,
                    implode(', ', array_column($conflicts, 'glossary'))
                ));
            }
            $result[] = reset($values);
        }
        return $result;
    }

    public static function specificity(string $entry, string $requested): int
    {
        $parts = explode('-', $entry);
        if ($entry === $requested) {
            return count($parts);
        }
        $requestedParts = explode('-', $requested);
        if ($parts[0] !== $requestedParts[0] || array_diff($parts, $requestedParts) !== []) {
            return -1;
        }
        return count($parts) - 1;
    }
}
