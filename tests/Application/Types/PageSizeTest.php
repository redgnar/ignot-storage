<?php

declare(strict_types=1);

namespace App\Tests\Application\Types;

use App\Application\Types\PageSize;
use App\Domain\Types\Exception\ValueNotValid;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PageSizeTest extends TestCase
{
    #[TestWith([1])]
    #[TestWith([100])]
    public function testItKeepsASizeWithinTheLimits(int $value): void
    {
        // WHEN
        $size = new PageSize($value);

        // THEN
        self::assertSame($value, $size->value);
    }

    #[TestWith([0])]
    #[TestWith([101])]
    public function testItRefusesASizeOutsideThem(int $value): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid('A page has 1 to 100 elements.'));

        // WHEN
        new PageSize($value);
    }
}
