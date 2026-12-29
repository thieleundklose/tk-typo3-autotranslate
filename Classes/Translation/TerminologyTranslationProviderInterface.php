<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

interface TerminologyTranslationProviderInterface extends TranslationProviderInterface
{
    /** Prepare a provider resource if required. Called during publication, outside a translation request. */
    public function prepareTerminology(Terminology $terminology): void;

    /** Bind the published terms to a reusable provider without altering the original instance. */
    public function withTerminology(Terminology $terminology): TranslationProviderInterface;
}
