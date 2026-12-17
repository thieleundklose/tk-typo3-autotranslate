<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

final class TranslatedText
{
    public string $text;
    public ?string $detectedSourceLang;
    public ?int $billedCharacters;
    public ?string $modelTypeUsed;

    public function __construct(
        string $text,
        ?string $detectedSourceLang = null,
        ?int $billedCharacters = null,
        ?string $modelTypeUsed = null
    ) {
        $this->text = $text;
        $this->detectedSourceLang = $detectedSourceLang;
        $this->billedCharacters = $billedCharacters;
        $this->modelTypeUsed = $modelTypeUsed;
    }
}
