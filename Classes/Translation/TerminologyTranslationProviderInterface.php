<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

interface TerminologyTranslationProviderInterface extends TranslationProviderInterface
{
    /** Prepare a provider resource when terminology becomes effective, before it is used for translation. */
    public function prepareTerminology(Terminology $terminology): void;

    /** Bind the published terms to a reusable provider without altering the original instance. */
    public function withTerminology(Terminology $terminology): TranslationProviderInterface;
}
