<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Tests\Unit\Utility;

use ThieleUndKlose\Autotranslate\Translation\TerminologyResolver;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class TerminologyResolverTest extends UnitTestCase
{
    public function testStoredLocaleWithoutScriptStillMatchesExpandedSiteLocale(): void
    {
        self::assertSame(1, TerminologyResolver::specificity('zh-cn', 'zh-hans-cn'));
        self::assertSame(3, TerminologyResolver::specificity('zh-hans-cn', 'zh-hans-cn'));
        self::assertSame(-1, TerminologyResolver::specificity('zh-hk', 'zh-hans-cn'));
    }
}
