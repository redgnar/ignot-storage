<?php

declare(strict_types=1);

namespace App\Tests\Domain\Migrations;

use App\Domain\Migrations\WrittenNumber;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WrittenNumberTest extends TestCase
{
    #[TestWith(['0.123456789012345', 0.123456789012345])]
    #[TestWith(['0.1234567890123456', null])]
    #[TestWith(['0.00000123456789012345', 0.000_001_234_567_890_123_45])]
    #[TestWith(['12345678901234.5', 12_345_678_901_234.5])]
    #[TestWith(['12345678901234.50', 12_345_678_901_234.5])]
    #[TestWith(['12345678901234.25', null])]
    #[TestWith(['-100000000000000.0', -100_000_000_000_000.0])]
    #[TestWith(['1000000000000000', null])]
    #[TestWith(['-0.0', 0.0])]
    public function testADecimalNumberIsReadWhenNoDigitIsLost(string $written, ?float $expected): void
    {
        // WHEN
        $number = WrittenNumber::decimal($written);

        // THEN
        self::assertSame($expected, $number);
        self::assertSame($expected === null ? null : json_encode($expected), $number === null ? null : json_encode($number));
    }

    #[TestWith(['-12.00', -12])]
    #[TestWith(['-0', 0])]
    #[TestWith(['-0.00', 0])]
    #[TestWith(['-07', null])]
    #[TestWith(['1.01', null])]
    public function testAWholeNumberIsReadWhenItIsWrittenLikeOne(string $written, ?int $expected): void
    {
        self::assertSame($expected, WrittenNumber::whole($written));
    }
}
