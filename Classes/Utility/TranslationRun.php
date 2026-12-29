<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Utility;

/** State shared by the queue and recursive references, limited to one translation run. */
final class TranslationRun
{
    private array $completed = [];
    private array $existing = [];
    private array $changes = [];
    private array $glossaryRevisions = [];

    public function glossaryRevision(string $apiKey, string $id, string $source, string $target, callable $fetch): string
    {
        $key = hash('sha256', serialize([$apiKey, $id, $source, $target]));
        return $this->glossaryRevisions[$key] ??= $fetch();
    }

    public function rememberChanges(string $table, int $uid, ?array $fields): void
    {
        $this->changes[$table][$uid] = $fields;
    }

    public function changedFields(
        string $table,
        int $uid,
        int $language,
        bool $exists = false,
        ?array $defaultChanges = null
    ): ?array {
        if (!$this->existed($table, $uid, $language, $exists)) {
            return null;
        }

        $changes = $this->changes[$table] ?? [];
        return array_key_exists($uid, $changes) ? $changes[$uid] : $defaultChanges;
    }

    public function rememberExisting(string $table, int $uid, int $language, bool $exists): void
    {
        $this->existing[$table][$uid][$language] = $exists;
    }

    public function existed(string $table, int $uid, int $language, bool $fallback): bool
    {
        return $this->existing[$table][$uid][$language] ?? $fallback;
    }

    public function pending(string $table, int $uid, int $language, array $columns): array
    {
        return array_values(array_diff($columns, $this->completed[$table][$uid][$language] ?? []));
    }

    public function complete(string $table, int $uid, int $language, array $columns): void
    {
        $this->completed[$table][$uid][$language] = array_unique(array_merge(
            $this->completed[$table][$uid][$language] ?? [],
            $columns
        ));
    }

    /** Stable dependency order; cycles are visited once rather than recursed indefinitely. */
    public static function order(array $items, array $parents): array
    {
        $visited = [];
        $ordered = [];
        $visit = static function ($key) use (&$visit, &$visited, &$ordered, $items, $parents): void {
            if (isset($visited[$key]) || !isset($items[$key])) {
                return;
            }
            $visited[$key] = true;
            foreach ($parents[$key] ?? [] as $parent) {
                $visit($parent);
            }
            $ordered[$key] = $items[$key];
        };
        foreach (array_keys($items) as $key) {
            $visit($key);
        }
        return $ordered;
    }
}
