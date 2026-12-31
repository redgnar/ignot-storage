<?php

declare(strict_types=1);

namespace App\Application\Migrations\Formula;

/** What an operator or a function is given: as many values as it takes, each of the kind that was checked. */
final readonly class Arguments
{
    /** @var list<string|int|float|bool> */
    private array $values;

    public function __construct(string|int|float|bool ...$values)
    {
        $this->values = array_values($values);
    }

    public function text(int $index = 0): string
    {
        $value = $this->values[$index];

        return \is_string($value) ? $value : throw new \LogicException('The kinds were checked.');
    }

    public function number(int $index = 0): int|float
    {
        $value = $this->values[$index];

        return \is_int($value) || \is_float($value) ? $value : throw new \LogicException('The kinds were checked.');
    }

    public function isTrue(): bool
    {
        return $this->values[0] === true;
    }

    /** @return int below, at or above zero, as the first is below, the same as or above the second */
    public function order(): int
    {
        [$one, $other] = $this->values;

        return \is_string($one) && \is_string($other) ? strcmp($one, $other) : $one <=> $other;
    }
}
