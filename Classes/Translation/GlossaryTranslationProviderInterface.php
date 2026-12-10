<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

interface GlossaryTranslationProviderInterface extends TranslationProviderInterface
{
    /** @return list<string> IDs that can be matched to the TYPO3 glossary records */
    public function getGlossaryIds(): array;

    /**
     * Scope the same translation profile to this glossary and keep the original
     * provider reusable for other requests.
     */
    public function withGlossary(string $glossaryId): TranslationProviderInterface;
}
