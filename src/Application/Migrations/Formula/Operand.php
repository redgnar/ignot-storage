<?php

declare(strict_types=1);

namespace App\Application\Migrations\Formula;

use App\Domain\Migrations\FormerValues;
use App\Domain\Types\Exception\ValueNotValid;

/** A part of a formula that was checked. */
final readonly class Operand
{
    /**
     * @param FormulaKind|null $kind null for "null" itself, which can stand for any
     * @param \Closure(FormerValues, FormulaWork): (string|int|float|bool|null) $value
     * @param (\Closure(FormerValues, FormulaWork): ?string)|null $written when it is not written like any other value of the kind
     * @param string|null $constant the text, when it is always the same one
     */
    public function __construct(public ?FormulaKind $kind, private \Closure $value, private ?\Closure $written = null, public ?string $constant = null) {}

    /**
     * What is made of the values of others. Without one of them, there is none.
     *
     * @param \Closure(FormulaWork, Arguments): (string|int|float|bool) $make
     */
    public static function madeOf(FormulaKind $kind, \Closure $make, self ...$others): self
    {
        return new self($kind, static function (FormerValues $values, FormulaWork $work) use ($make, $others): string|int|float|bool|null {
            $given = [];

            foreach ($others as $other) {
                $value = $other->value($values, $work);

                if ($value === null) {
                    return null;
                }

                $given[] = $value;
            }

            return $make($work, new Arguments(...$given));
        });
    }

    /** @throws ValueNotValid */
    public function value(FormerValues $values, FormulaWork $work): string|int|float|bool|null
    {
        $work->part();

        return ($this->value)($values, $work);
    }

    /** The same as a text. */
    public function asText(): self
    {
        return new self(FormulaKind::Text, $this->written ?? function (FormerValues $values, FormulaWork $work): ?string {
            $value = $this->value($values, $work);

            return $value === null ? null : FormulaWork::written($value);
        });
    }
}
