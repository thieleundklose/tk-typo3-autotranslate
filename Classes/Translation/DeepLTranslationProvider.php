<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

use DeepL\TextResult;
use DeepL\TranslateTextOptions;
use DeepL\Translator;
use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class DeepLTranslationProvider implements GlossaryTranslationProviderInterface, TerminologyTranslationProviderInterface
{
    private Translator $client;
    private ?string $glossaryId;
    private ?string $apiKey;

    public function __construct(Translator $client, ?string $glossaryId = null, ?string $apiKey = null)
    {
        $this->client = $client;
        $this->glossaryId = $glossaryId;
        $this->apiKey = $apiKey;
    }

    public function translate(array $texts, ?string $sourceLanguage, string $targetLanguage, bool $html = false): array
    {
        $options = [TranslateTextOptions::SPLIT_SENTENCES => true];
        if ($html) {
            $options[TranslateTextOptions::TAG_HANDLING] = 'html';
        }
        if ($this->glossaryId !== null) {
            $options[TranslateTextOptions::GLOSSARY] = $this->glossaryId;
        }

        $results = $this->client->translateText($texts, $sourceLanguage, $targetLanguage, $options);
        return array_map(static fn (TextResult $result): TranslatedText => new TranslatedText(
            $result->text,
            $result->detectedSourceLang,
            $result->billedCharacters ?? null,
            $result->modelTypeUsed ?? null
        ), $results);
    }

    public function getLanguages(string $type): array
    {
        $languages = $type === 'source' ? $this->client->getSourceLanguages() : $this->client->getTargetLanguages();
        return array_map(static fn ($language): array => [$language->name, $language->code], $languages);
    }

    public function getCacheIdentifier(): string
    {
        return 'deepl:' . hash('sha256', (string)$this->apiKey) . ':' . (string)$this->glossaryId;
    }

    public function getGlossaryIds(): array
    {
        return array_values(array_filter(
            array_map(static fn ($glossary): string => (string)$glossary->glossaryId, $this->client->listGlossaries()),
            static fn (string $glossaryId): bool => $glossaryId !== ''
        ));
    }

    public function withGlossary(string $glossaryId): TranslationProviderInterface
    {
        return new self($this->client, $glossaryId, $this->apiKey);
    }

    public function prepareTerminology(Terminology $terminology): void
    {
        GeneralUtility::makeInstance(DeepLTerminologyStore::class)->prepare((string)$this->apiKey, $terminology);
    }

    public function withTerminology(Terminology $terminology): TranslationProviderInterface
    {
        return $this->withGlossary(
            GeneralUtility::makeInstance(DeepLTerminologyStore::class)->getId((string)$this->apiKey, $terminology)
        );
    }
}
