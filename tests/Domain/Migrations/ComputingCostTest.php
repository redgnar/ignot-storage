<?php

declare(strict_types=1);

namespace App\Tests\Domain\Migrations;

use App\Domain\Migrations\ComputingCost;
use App\Domain\Migrations\Exception\FormulaNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Error\ErrorReport;
use PHPUnit\Framework\TestCase;

final class ComputingCostTest extends TestCase
{
    public function testItIsSpentToTheLastByte(): void
    {
        // GIVEN
        $cost = new ComputingCost();
        $cost->take(ComputingCost::MAX_BYTES - 1);
        $cost->take(1);

        // THEN
        $this->expectException(ValueNotValid::class);
        $this->expectExceptionMessage('Computing the values of this object goes through more than 40000000 bytes.');
        $cost->take(1);
    }

    public function testAFormulaSaysHowMuchIsWrongWithIt(): void
    {
        self::assertSame('The formula is not valid: 0 finding(s).', new FormulaNotValid(ErrorReport::none())->getMessage());
    }
}
