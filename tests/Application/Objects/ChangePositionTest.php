<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Objects\ChangePosition;
use App\Domain\Types\Exception\ValueNotValid;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ChangePositionTest extends TestCase
{
    #[TestWith(['220', null, null, 220])]
    #[TestWith(['v2.1', null, 2, 1])]
    #[TestWith(['0123abcd.v12.222', '0123abcd', 12, 222])]
    public function testItIsReadAsItWasWritten(string $text, ?string $mark, ?int $version, int $number): void
    {
        // WHEN
        $position = ChangePosition::read($text);

        // THEN
        self::assertSame([$mark, $version, $number, $text], [$position->mark?->value, $position->version?->value, $position->number->value, $position->toString()]);
    }

    #[TestWith([''])]
    #[TestWith(['0'])]
    #[TestWith(['v0.1'])]
    #[TestWith(['v1.0'])]
    #[TestWith(['v1.'])]
    #[TestWith(['v1'])]
    #[TestWith(['0123abcd.1'])]
    #[TestWith(['0123abc.v1.1'])]
    #[TestWith(["v1.1\n"])]
    public function testAnythingElseIsNone(string $text): void
    {
        $this->expectException(ValueNotValid::class);

        ChangePosition::read($text);
    }
}
