<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

use ThieleUndKlose\Autotranslate\Service\TranslationCacheService;
use ThieleUndKlose\Autotranslate\Utility\DeeplApiHelper;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class TranslationProviderFactory
{
    public static function create(?string $apiKey): TranslationProviderInterface
    {
        return self::customProvider() ?? new DeepLTranslationProvider(DeeplApiHelper::createTranslator((string)$apiKey), null, $apiKey);
    }

    public static function usesCustomProvider(): bool
    {
        return self::configuredProviderClass() !== '';
    }

    /**
     * A custom provider is valid when its TYPO3 service can be resolved. A
     * successful check leaves usage and charactersLeft null in that case.
     * For DeepL, the status also reflects API key validation and usage.
     *
     * @return array{
     *     isValid: bool,
     *     usage: \DeepL\Usage|null,
     *     charactersLeft: int|null,
     *     error: string|null,
     *     warning: string|null
     * }
     */
    public static function checkConfiguration(?string $apiKey): array
    {
        try {
            if (self::customProvider() === null) {
                return DeeplApiHelper::checkApiKey($apiKey);
            }
        } catch (\Throwable $error) {
            return ['isValid' => false, 'usage' => null, 'charactersLeft' => 0, 'error' => $error->getMessage(), 'warning' => null];
        }

        return ['isValid' => true, 'usage' => null, 'charactersLeft' => null, 'error' => null, 'warning' => null];
    }

    /**
     * @param 'source'|'target' $type
     * @return list<array{string, string}> Pairs of display name and language code
     */
    public static function getCachedLanguages(?string $apiKey, string $type): array
    {
        if (!in_array($type, ['source', 'target'], true)) {
            throw new \InvalidArgumentException('Expected source or target language type.');
        }

        try {
            $provider = self::customProvider();
            if ($provider === null) {
                return $apiKey ? DeeplApiHelper::getCachedLanguages($apiKey, $type) : [];
            }

            $profile = md5(serialize([get_class($provider), $provider->getCacheIdentifier()]));
            return TranslationCacheService::getLanguageList(
                'provider_' . $type . '_languages_' . $profile,
                static fn (): array => $provider->getLanguages($type)
            );
        } catch (\Throwable $error) {
            return [];
        }
    }

    private static function customProvider(): ?TranslationProviderInterface
    {
        $class = self::configuredProviderClass();
        if ($class === '') {
            return null;
        }

        $container = GeneralUtility::getContainer();
        $serviceId = ltrim($class, '\\');
        $provider = $container->has($serviceId) ? $container->get($serviceId) : null;
        if (!$provider instanceof TranslationProviderInterface) {
            throw new \RuntimeException(sprintf('Translation provider "%s" must be a public service implementing %s.', $class, TranslationProviderInterface::class));
        }

        return $provider;
    }

    private static function configuredProviderClass(): string
    {
        $class = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass'] ?? '';
        return is_string($class) ? trim($class) : '';
    }
}
