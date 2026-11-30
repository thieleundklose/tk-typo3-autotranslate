<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

final class TranslatedText
{
    public function __construct(
        public readonly string $text,
        public readonly ?string $detectedSourceLang = null,
        public readonly ?int $billedCharacters = null,
        public readonly ?string $modelTypeUsed = null
    ) {
    }
}
