<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

final class TerminologyScopedProvider implements TranslationProviderInterface
{
    private TranslationProviderInterface $provider;
    private string $cacheIdentifier;

    public function __construct(
        TerminologyTranslationProviderInterface $provider,
        Terminology $terminology
    ) {
        $this->provider = $provider->withTerminology($terminology);
        $this->cacheIdentifier = hash('sha256', serialize([
            get_class($provider),
            $provider->getCacheIdentifier(),
            $this->provider->getCacheIdentifier(),
            $terminology->fingerprint(),
        ]));
    }

    public function translate(array $texts, ?string $sourceLanguage, string $targetLanguage, bool $html = false): array
    {
        return $this->provider->translate($texts, $sourceLanguage, $targetLanguage, $html);
    }

    public function getLanguages(string $type): array
    {
        return $this->provider->getLanguages($type);
    }

    public function getCacheIdentifier(): string
    {
        return $this->cacheIdentifier;
    }
}
