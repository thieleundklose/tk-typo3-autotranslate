<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

interface TranslationProviderInterface
{
    /**
     * Translate each input independently and return one result per input in
     * the same order. A null source language requests auto-detection.
     * In HTML mode, preserve markup, attributes and placeholders such as
     * __ATTR__1__ exactly so AutoTranslate can restore translated attributes.
     *
     * @param list<string> $texts
     * @return list<TranslatedText>
     * @throws \Exception If any input cannot be translated.
     */
    public function translate(array $texts, ?string $sourceLanguage, string $targetLanguage, bool $html = false): array;

    /**
     * @param 'source'|'target' $type
     * @return list<array{string, string}> Pairs of display name and language code
     */
    public function getLanguages(string $type): array;

    /**
     * Identify the translation profile for this provider, for example its model.
     * Change this when the profile's languages or output may change. Omit credentials.
     */
    public function getCacheIdentifier(): string;
}
