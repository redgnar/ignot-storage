<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Precision;
use App\Domain\Types\Field\Scale;
use App\Domain\Types\Major;
use App\Domain\Types\Minor;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NumbersTest extends TestCase
{
    /** @param class-string<Major|Minor|Precision|Scale> $class */
    #[TestWith([Major::class, 1])]
    #[TestWith([Minor::class, 0])]
    #[TestWith([Precision::class, 1])]
    #[TestWith([Precision::class, 15])]
    #[TestWith([Scale::class, 0])]
    #[TestWith([Scale::class, 15])]
    public function testItKeepsANumberWithinItsLimits(string $class, int $value): void
    {
        // WHEN
        $number = new $class($value);

        // THEN
        self::assertSame($value, $number->value);
    }

    /** @param class-string<Major|Minor|Precision|Scale> $class */
    #[TestWith([Major::class, 0, 'A major version is at least 1.'])]
    #[TestWith([Minor::class, -1, 'A minor version is at least 0.'])]
    #[TestWith([Precision::class, 0, 'A precision is from 1 to 15.'])]
    #[TestWith([Precision::class, 16, 'A precision is from 1 to 15.'])]
    #[TestWith([Scale::class, -1, 'A scale is from 0 to 15.'])]
    #[TestWith([Scale::class, 16, 'A scale is from 0 to 15.'])]
    public function testItRefusesANumberOutsideThem(string $class, int $value, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        new $class($value);
    }
}
