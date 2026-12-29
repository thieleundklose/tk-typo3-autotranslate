<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Translation;

final class GlossaryMode
{
    public const NATIVE = 'autotranslate';
    public const WEBVISION = 'webvision';
    public const OFF = 'off';

    public static function allowsSiteGlossaries(array $configuration): bool
    {
        return ($configuration['autotranslateGlossaryMode'] ?? '') !== self::OFF;
    }

    public static function resolve(array $configuration, bool $webVisionLoaded): string
    {
        $mode = $configuration['autotranslateGlossaryMode'] ?? 'automatic';
        if ($mode === self::WEBVISION) {
            return $webVisionLoaded ? self::WEBVISION : self::OFF;
        }
        if (in_array($mode, [self::NATIVE, self::OFF], true)) {
            return $mode;
        }

        if (!$webVisionLoaded) {
            return self::NATIVE;
        }

        return !empty($configuration['autotranslateUseDeeplGlossary']) ? self::WEBVISION : self::OFF;
    }
}
