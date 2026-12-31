<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;

/** How much one request can open. */
final class OpeningBudget
{
    /** Counted as often as they are shown. */
    public const int MAX_OBJECTS = 10_000;

    /** An object is read once and written as often as it is shown, with its empty fields. */
    public const int MAX_VALUES = 100_000;

    public const int MAX_BYTES = 10_000_000;

    private int $objects = 0;

    private int $values = 0;

    private int $bytes = 0;

    /** @throws QueryNotValid */
    public function count(int $more): void
    {
        if (($this->objects += $more) > self::MAX_OBJECTS) {
            throw new QueryNotValid(new QueryFinding('select', 'query.too_many_objects', \sprintf('More than %d objects and files would be opened. Ask for fewer objects, or open less of them.', self::MAX_OBJECTS)));
        }
    }

    /** @throws QueryNotValid */
    public function weigh(int $values, int $bytes): void
    {
        if (($this->values += $values) > self::MAX_VALUES) {
            throw new QueryNotValid(new QueryFinding('select', 'query.too_many_values', \sprintf('What is opened would show more than %d values. Ask for fewer objects, or open less of them.', self::MAX_VALUES)));
        }

        if (($this->bytes += $bytes) > self::MAX_BYTES) {
            throw new QueryNotValid(new QueryFinding('select', 'query.too_large', \sprintf('What is opened would take more than %d MB. Ask for fewer objects, or open less of them.', intdiv(self::MAX_BYTES, 1_000_000))));
        }
    }
}
