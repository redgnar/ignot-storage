<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\StoreMark;
use App\Domain\Types\Exception\ValueNotValid;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class StoreMarkTest extends TestCase
{
    public function testEachIsAnother(): void
    {
        // WHEN
        $mark = StoreMark::random();

        // THEN
        self::assertTrue($mark->equals(new StoreMark($mark->value)));
        self::assertFalse($mark->equals(StoreMark::random()));
        self::assertFalse($mark->equals(null));
    }

    #[TestWith(['0123abc'])]
    #[TestWith(['0123abcde'])]
    #[TestWith(['0123ABCD'])]
    #[TestWith(["0123abcd\n"])]
    public function testAnythingElseIsNoMark(string $value): void
    {
        $this->expectException(ValueNotValid::class);

        new StoreMark($value);
    }
}
