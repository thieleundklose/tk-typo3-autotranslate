<?php
declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Utility;

use DeepL\Translator;
use DeepL\AuthorizationException;
use DeepL\DeepLException;
use DeepL\TooManyRequestsException;
use DeepL\TranslatorOptions;
use Psr\Http\Message\ResponseInterface;
use ThieleUndKlose\Autotranslate\Service\TranslationCacheService;
use ThieleUndKlose\Autotranslate\Translation\DeepLTranslationProvider;
use TYPO3\CMS\Core\Http\RequestFactory;

class DeeplApiHelper
{
    /**
     * Cache validation results per request to avoid hitting DeepL for every record.
     *
     * @var array<string,array>
     */
    private static array $apiKeyCheckCache = [];

    public static function createTranslator(string $apiKey): Translator
    {
        return new Translator($apiKey, self::translatorOptions());
    }

    public static function endpoint(string $apiKey): string
    {
        return substr($apiKey, -3) === ':fx' ? 'https://api-free.deepl.com' : 'https://api.deepl.com';
    }

    public static function requestWithBackoff(
        RequestFactory $requests, string $url, string $method, array $options
    ): ResponseInterface {
        foreach ([250000, 500000] as $delay) {
            $response = $requests->request($url, $method, $options);
            if (!in_array($response->getStatusCode(), [429, 500, 502, 503, 504, 529], true)) {
                return $response;
            }

            $retryAfter = trim($response->getHeaderLine('Retry-After'));
            if ($retryAfter !== '') {
                $now = time();
                $retryDate = ctype_digit($retryAfter) ? $now + (int)$retryAfter : strtotime($retryAfter);
                if ($retryDate !== false) {
                    $seconds = max(0, $retryDate - $now);
                    if ($seconds > 5) {
                        return $response;
                    }
                    $delay = $seconds * 1000000;
                }
            }
            if ($delay > 0) {
                usleep($delay);
            }
        }
        return $requests->request($url, $method, $options);
    }

    /**
     * Prüft, ob der DeepL API-Key gültig ist und gibt optional die Usage zurück.
     *
     * @param ?string $apiKey
     * @return array ['isValid' => bool, 'usage' => \DeepL\Usage|null, 'error' => string|null]
     */
    public static function checkApiKey(?string $apiKey): array
    {
        if (!$apiKey) {
            return [
                'isValid' => false,
                'usage' => null,
                'charactersLeft' => 0,
                'error' => null,
                'warning' => null,
            ];
        }

        if (isset(self::$apiKeyCheckCache[$apiKey])) {
            return self::$apiKeyCheckCache[$apiKey];
        }

        try {
            $translator = self::createTranslator($apiKey);
            $usage = $translator->getUsage();
            $charactersLeft = null;
            if (is_object($usage) && isset($usage->character)) {
                $charactersLeft = $usage->character->limit - $usage->character->count;
            }
            return self::$apiKeyCheckCache[$apiKey] = [
                'isValid' => true,
                'usage' => $usage,
                'charactersLeft' => $charactersLeft,
                'error' => null,
                'warning' => null,
            ];
        } catch (AuthorizationException $e) {
            return self::$apiKeyCheckCache[$apiKey] = [
                'isValid' => false,
                'usage' => null,
                'charactersLeft' => 0,
                'error' => $e->getMessage(),
                'warning' => null,
            ];
        } catch (TooManyRequestsException $e) {
            return self::$apiKeyCheckCache[$apiKey] = [
                'isValid' => true,
                'usage' => null,
                'charactersLeft' => null,
                'error' => null,
                'warning' => 'DeepL is temporarily rate limiting requests: ' . $e->getMessage(),
            ];
        } catch (DeepLException $e) {
            return self::$apiKeyCheckCache[$apiKey] = [
                'isValid' => false,
                'usage' => null,
                'charactersLeft' => 0,
                'error' => 'DeepL error: ' . $e->getMessage(),
                'warning' => null,
            ];
        } catch (\Throwable $e) {
            return self::$apiKeyCheckCache[$apiKey] = [
                'isValid' => false,
                'usage' => null,
                'charactersLeft' => 0,
                'error' => 'Unexpected error: ' . $e->getMessage(),
                'warning' => null,
            ];
        }
    }

    /**
     * Get DeepL languages (source or target) with caching in var/cache/autotranslate.
     *
     * @param string $apiKey
     * @param string $type 'source' or 'target'
     * @return array
     */
    public static function getCachedLanguages(string $apiKey, string $type = 'source'): array
    {
        if (!in_array($type, ['source', 'target'], true)) {
            throw new \InvalidArgumentException(sprintf('Invalid type "%s". Allowed values are "source" or "target".', $type));
        }
        $cacheIdentifier = 'deepl_' . $type . '_languages_' . md5($apiKey);

        try {
            return TranslationCacheService::getLanguageList(
                $cacheIdentifier,
                static fn (): array => (new DeepLTranslationProvider(self::createTranslator($apiKey)))->getLanguages($type)
            );
        } catch (\Exception $e) {
            return [];
        }
    }

    private static function translatorOptions(): array
    {
        $proxy = self::resolveProxy();
        if ($proxy === null) {
            return [];
        }

        return [
            TranslatorOptions::PROXY => $proxy,
        ];
    }

    private static function resolveProxy(): ?string
    {
        $proxy = $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] ?? null;

        if (is_string($proxy)) {
            $proxy = trim($proxy);
            return $proxy !== '' ? $proxy : null;
        }

        if (is_array($proxy)) {
            foreach (['https', 'http'] as $scheme) {
                if (isset($proxy[$scheme]) && is_string($proxy[$scheme])) {
                    $schemeProxy = trim($proxy[$scheme]);
                    if ($schemeProxy !== '') {
                        return $schemeProxy;
                    }
                }
            }
        }

        return null;
    }
}
