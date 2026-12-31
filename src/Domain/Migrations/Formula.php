<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Exception\ValueNotValid;

/** Computes the value of one field. The same values always make the same one, and nothing else happens. */
interface Formula
{
    /**
     * @return ComputedValue|null null for no value
     *
     * @throws ValueNotValid when nothing can be computed from these values
     */
    public function compute(FormerValues $values): ?ComputedValue;

    /** Whether a field it names has a value, also when nothing comes of it. */
    public function hasSource(FormerValues $values): bool;
}
