<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Tests\Unit\Utility;

use PHPUnit\Framework\TestCase;
use ThieleUndKlose\Autotranslate\Utility\TranslationRun;
use ThieleUndKlose\Autotranslate\Utility\Translator;

final class TranslationRunTest extends TestCase
{
    public function testCompletedFieldsAreScopedToRecordTableAndLanguage(): void
    {
        $run = new TranslationRun();
        $run->complete('page', 1, 1, ['title']);
        self::assertSame(['description'], $run->pending('page', 1, 1, ['title', 'description']));
        self::assertSame(['title'], $run->pending('page', 1, 2, ['title']));
        self::assertSame(['title'], $run->pending('form', 1, 1, ['title']));
        self::assertSame(['title'], $run->pending('page', 2, 1, ['title']));
        self::assertSame(['title'], (new TranslationRun())->pending('page', 1, 1, ['title']));
    }

    public function testFreshLocalizationIsNotMistakenForExistingTranslation(): void
    {
        $run = new TranslationRun();
        $run->rememberExisting('page', 1, 1, false);
        $run->rememberExisting('page', 1, 2, true);
        self::assertFalse($run->existed('page', 1, 1, true));
        self::assertTrue($run->existed('page', 1, 2, true));
        self::assertTrue($run->existed('page', 2, 1, true));
    }

    public function testParentsPrecedeChildrenIncludingSelfReferencingTables(): void
    {
        self::assertSame(['form:1', 'page:1', 'page:2'], array_keys(TranslationRun::order(
            ['page:2' => [], 'page:1' => [], 'form:1' => []],
            ['page:2' => ['page:1'], 'page:1' => ['form:1']]
        )));
    }

    public function testCyclicAndMissingDependenciesDoNotLoseRecords(): void
    {
        $items = ['a' => 1, 'b' => 2];
        $ordered = TranslationRun::order($items, ['a' => ['b', 'missing'], 'b' => ['a']]);
        ksort($ordered);
        self::assertSame($items, $ordered);
    }

    public function testExistingReferencesOnlyTranslateChangesButNewLanguagesTranslateAllFields(): void
    {
        $run = new TranslationRun();
        $run->rememberExisting('page', 1, 1, true);
        $run->rememberExisting('page', 1, 2, false);
        $run->rememberChanges('page', 1, ['title']);
        self::assertSame(['title'], $run->referenceColumns('page', 1, 1, ['title', 'description']));
        self::assertSame(['title', 'description'], $run->referenceColumns('page', 1, 2, ['title', 'description']));
        $run->complete('page', 1, 1, ['title']);
        self::assertSame([], $run->referenceColumns('page', 1, 1, ['title', 'description']));
        $run->rememberChanges('page', 1, []);
        self::assertSame([], $run->changedFields('page', 1, 1));
        self::assertNull($run->changedFields('page', 1, 2));
    }

    public function testScopeIsRestoredAfterNestedRunThrows(): void
    {
        $property = new \ReflectionProperty(Translator::class, 'translationRun');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        self::assertNull($property->getValue());
        $outer = new TranslationRun();
        Translator::withTranslationRun(function () use ($property, $outer): void {
            self::assertSame($outer, $property->getValue());
            try {
                Translator::withTranslationRun(static function (): void {
                    throw new \RuntimeException('failure');
                }, new TranslationRun());
            } catch (\RuntimeException $exception) {
                self::assertSame('failure', $exception->getMessage());
            }
            self::assertSame($outer, $property->getValue());
        }, $outer);
        self::assertNull($property->getValue());
    }
}
