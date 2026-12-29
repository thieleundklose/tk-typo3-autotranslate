<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

use ThieleUndKlose\Autotranslate\Utility\DeeplApiHelper;
use TYPO3\CMS\Core\Http\RequestFactory;

final class DeepLGlossaryTranslationProvider implements TranslationProviderInterface
{
    private DeepLTranslationProvider $provider;
    private RequestFactory $requests;
    private string $apiKey;
    /** @var array<string, string> Glossary IDs and their dictionary revisions, in request order. */
    private array $revisions;

    public function __construct(DeepLTranslationProvider $provider, RequestFactory $requests, string $apiKey, array $revisions)
    {
        $this->provider = $provider;
        $this->requests = $requests;
        $this->apiKey = $apiKey;
        $this->revisions = $revisions;
    }

    public function translate(array $texts, ?string $sourceLanguage, string $targetLanguage, bool $html = false): array
    {
        $payload = [
            'text' => array_values($texts),
            'source_lang' => strtoupper(TerminologyResolver::baseLanguage((string)$sourceLanguage)),
            'target_lang' => strtoupper(TerminologyResolver::language($targetLanguage)),
            'split_sentences' => '1',
            'show_billed_characters' => true,
            'glossary_ids' => array_map('strval', array_keys($this->revisions)),
        ];
        if ($html) {
            $payload['tag_handling'] = 'html';
        }

        // The SDK bundled with Classic installations only supports a single glossary ID.
        $options = [
            'headers' => ['Authorization' => 'DeepL-Auth-Key ' . $this->apiKey],
            'json' => $payload,
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 30,
        ];
        try {
            $response = DeeplApiHelper::requestWithBackoff(
                $this->requests,
                DeeplApiHelper::endpoint($this->apiKey) . '/v2/translate',
                'POST',
                $options
            );
        } catch (\Exception $error) {
            throw new \RuntimeException('The DeepL translation request failed. Check the connection and try again.');
        }
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $body = json_decode((string)$response->getBody(), true);
            $detail = $body['message'] ?? $body['error']['message'] ?? null;
            $message = sprintf('DeepL rejected the translation request (HTTP %d).', $status);
            if (is_string($detail)) {
                $message .= ' ' . mb_substr(str_replace($this->apiKey, '[redacted]', $detail), 0, 300);
            }
            throw new \RuntimeException($message, $status);
        }
        $result = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_array($result['translations'] ?? null)) {
            throw new \UnexpectedValueException('DeepL did not return any translations.');
        }
        return array_map(static fn (array $translation): TranslatedText => new TranslatedText(
            $translation['text'],
            $translation['detected_source_language'] ?? null,
            $translation['billed_characters'] ?? null,
            $translation['model_type_used'] ?? null
        ), $result['translations']);
    }

    public function getLanguages(string $type): array
    {
        return $this->provider->getLanguages($type);
    }

    public function getCacheIdentifier(): string
    {
        return hash('sha256', serialize([$this->provider->getCacheIdentifier(), $this->revisions]));
    }
}
