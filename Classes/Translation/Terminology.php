<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

final class Terminology
{
    public string $sourceLanguage;
    public string $targetLanguage;
    /** @var list<array{source: string, target: string}> */
    public array $entries;

    /** @param list<array{source: string, target: string}> $entries */
    public function __construct(string $sourceLanguage, string $targetLanguage, array $entries)
    {
        $this->sourceLanguage = $sourceLanguage;
        $this->targetLanguage = $targetLanguage;
        $this->entries = $entries;
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([$this->sourceLanguage, $this->targetLanguage, $this->entries], JSON_THROW_ON_ERROR));
    }
}
