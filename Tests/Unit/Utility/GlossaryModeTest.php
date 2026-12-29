<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Tests\Unit\Utility;

use ThieleUndKlose\Autotranslate\Translation\GlossaryMode;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class GlossaryModeTest extends UnitTestCase
{
    public function testAutomaticKeepsExistingWebVisionOptInAndOptOut(): void
    {
        self::assertSame(GlossaryMode::WEBVISION, GlossaryMode::resolve(['autotranslateUseDeeplGlossary' => true], true));
        self::assertSame(GlossaryMode::OFF, GlossaryMode::resolve(['autotranslateUseDeeplGlossary' => false], true));
        self::assertSame(GlossaryMode::OFF, GlossaryMode::resolve([], true));
        self::assertSame(GlossaryMode::NATIVE, GlossaryMode::resolve([], false));
    }

    public function testExplicitModeWins(): void
    {
        foreach ([GlossaryMode::NATIVE, GlossaryMode::WEBVISION, GlossaryMode::OFF] as $mode) {
            self::assertSame($mode, GlossaryMode::resolve([
                'autotranslateUseDeeplGlossary' => true,
                'autotranslateGlossaryMode' => $mode,
            ], true));
        }
    }

    public function testOnlyExplicitOffDisablesSiteGlossarySelections(): void
    {
        $automatic = ['autotranslateGlossaryMode' => 'automatic', 'autotranslateUseDeeplGlossary' => false];
        self::assertSame(GlossaryMode::OFF, GlossaryMode::resolve($automatic, true));
        self::assertTrue(GlossaryMode::allowsSiteGlossaries($automatic));
        self::assertFalse(GlossaryMode::allowsSiteGlossaries(['autotranslateGlossaryMode' => GlossaryMode::OFF]));
    }

    public function testExplicitWebVisionUsesNoGlossaryWhileTheExtensionIsInactive(): void
    {
        $configuration = ['autotranslateGlossaryMode' => GlossaryMode::WEBVISION, 'autotranslateUseDeeplGlossary' => true];
        self::assertSame(GlossaryMode::OFF, GlossaryMode::resolve($configuration, false));
        self::assertSame(GlossaryMode::WEBVISION, GlossaryMode::resolve($configuration, true));
    }

}
