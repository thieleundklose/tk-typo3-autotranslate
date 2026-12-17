<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Tests\Unit\Utility;

use PHPUnit\Framework\TestCase;
use ThieleUndKlose\Autotranslate\Utility\Translator;

final class TranslationRolesTest extends TestCase
{
    public function testOnlyIndependentTablesRespectStoredExclusionFlag(): void
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate'] ?? null;
        $tca = $GLOBALS['TCA'] ?? [];
        try {
            $GLOBALS['TCA']['child']['ctrl']['transOrigPointerField'] = 'l10n_parent';
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate'] = [
                'additionalTables' => '',
                'additionalReferenceTables' => 'child',
            ];
            $method = new \ReflectionMethod(Translator::class, 'isExcluded');
            if (PHP_VERSION_ID < 80100) {
                $method->setAccessible(true);
            }
            self::assertFalse($method->invoke(null, 'child', ['autotranslate_exclude' => 1]));
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['additionalTables'] = 'child';
            self::assertTrue($method->invoke(null, 'child', ['autotranslate_exclude' => '1']));
            self::assertFalse($method->invoke(null, 'child', ['autotranslate_exclude' => 0]));
            self::assertFalse($method->invoke(null, 'child', []));
        } finally {
            $GLOBALS['TCA'] = $tca;
            if ($configuration === null) {
                unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']);
            } else {
                $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate'] = $configuration;
            }
        }
    }
}
