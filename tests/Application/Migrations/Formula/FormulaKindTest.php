<?php

declare(strict_types=1);

namespace App\Tests\Application\Migrations\Formula;

use App\Application\Migrations\Formula\FormulaKind;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldOfUnknownKind;
use PHPUnit\Framework\TestCase;

final class FormulaKindTest extends TestCase
{
    public function testEveryKindOfFieldHasOne(): void
    {
        // GIVEN
        $others = ['integer' => FormulaKind::Number, 'decimal' => FormulaKind::Number, 'date' => FormulaKind::Date, 'datetime' => FormulaKind::DateTime, 'boolean' => FormulaKind::Boolean];

        foreach (Field::SIMPLE_KINDS as $kind => $class) {
            // THEN
            self::assertSame($others[$kind] ?? FormulaKind::Text, FormulaKind::of(new \ReflectionClass($class)->newInstanceWithoutConstructor()), $kind);
        }
    }

    public function testAKindThatNobodyThoughtOfIsNoText(): void
    {
        // THEN
        $this->expectException(\LogicException::class);

        // WHEN
        FormulaKind::of(new \ReflectionClass(FieldOfUnknownKind::class)->newInstanceWithoutConstructor());
    }
}
