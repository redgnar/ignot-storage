<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Advice;

use App\Application\Diagnostics\Shape\ComparisonKind;
use App\Application\Diagnostics\Shape\ConditionShape;
use App\Application\Diagnostics\Shape\EveryShape;
use App\Application\Diagnostics\Shape\FieldShape;
use App\Application\Diagnostics\Shape\IdShape;
use App\Application\Diagnostics\Shape\ListShape;
use App\Domain\Types\ComparedFields;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
use App\Domain\Types\Lookup;
use App\Domain\Types\UniqueFields;
use App\Domain\Types\UniqueRules;

/**
 * What an index needs to read a list from its first object to its last, with nothing to sort and nothing to pass over:
 * the fields that are compared with one value, and after them the one of the order.
 */
final readonly class LookupNeed
{
    /** @param FieldName|null $sort null for the order of the ids */
    private function __construct(public FieldNames $equal, public ?FieldName $sort) {}

    /** @return self|ListAdvice why there is no such index */
    public static function of(ListShape $shape): self|ListAdvice
    {
        $sort = $shape->sort?->value;
        $conditions = [...self::conditions($shape->filter), ...self::conditions($shape->profile)];
        $ofIds = array_filter($conditions, static fn(ConditionShape $one): bool => $one instanceof IdShape);

        // The objects are found by their ids, and what else they meet is read from them.
        if (array_any($ofIds, static fn(IdShape $one): bool => $one->among)) {
            return new self(new FieldNames(), null);
        }

        $conditions = array_diff_key($conditions, $ofIds);
        $search = array_find($conditions, static fn(ConditionShape $one): bool => array_any(FieldUses::in($one), static fn(FieldShape $field): bool => $field->kind->isSearch()));

        if ($search !== null) {
            return ListAdvice::none(Obstacle::PartOfAText, $search->toString());
        }

        if ($sort !== null && str_contains($sort, '.')) {
            return ListAdvice::none(Obstacle::InsideAPart, $sort);
        }

        $equal = $ranges = [];

        foreach ($conditions as $condition) {
            if (!$condition instanceof FieldShape) {
                return ListAdvice::none(Obstacle::NotOneValue, $condition->toString());
            }

            if (str_contains($condition->field->value, '.')) {
                return ListAdvice::none(Obstacle::InsideAPart, $condition->toString());
            }

            if ($condition->kind === ComparisonKind::Equal) {
                $equal[$condition->field->value] = new FieldName($condition->field->value);
            } elseif ($condition->kind->isRange()) {
                $ranges[] = $condition;
            } else {
                return ListAdvice::none(Obstacle::NotOneValue, $condition->toString());
            }
        }

        foreach ($ranges as $range) {
            if ($range->field->value !== $sort && !isset($equal[$range->field->value])) {
                return ListAdvice::none(Obstacle::RangeInOtherOrder, $range->toString());
            }
        }

        // Objects with one value of a field are in no order by it.
        $sorted = $sort === null || isset($equal[$sort]) ? null : new FieldName($sort);

        return \count($equal) > ComparedFields::MAX ? ListAdvice::none(Obstacle::TooManyFields) : new self(new FieldNames(...array_values($equal)), $sorted);
    }

    /** Whether the index that every filterable field has, or that of the ids, does it. */
    public function isOfOneField(): bool
    {
        return \count($this->names()) + ($this->sort === null ? 0 : 1) <= 1;
    }

    public function isServedBy(Lookup $lookup): bool
    {
        $wanted = $this->names();
        $has = array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($lookup->fields(), false));
        $first = \array_slice($has, 0, \count($wanted));
        sort($wanted);
        sort($first);

        return $first === $wanted && \array_slice($has, \count($wanted)) === ($this->sort === null ? [] : [$this->sort->value]);
    }

    /** Whether it can find one object at most, by the index that keeps it the only one. */
    public function isOfOneObject(UniqueRules $unique): bool
    {
        return array_any(iterator_to_array($unique, false), fn(UniqueFields $rule): bool => array_all(iterator_to_array($rule, false), fn(FieldName $name): bool => \in_array($name->value, $this->names(), true)));
    }

    /** @param array<string, float> $weights how much the lists that compare a field with one value cost: it comes first, because it may serve others too */
    public function lookup(array $weights): Lookup
    {
        $equal = $this->names();
        usort($equal, static fn(string $one, string $other): int => [$weights[$other] ?? 0, $one] <=> [$weights[$one] ?? 0, $other]);

        return new Lookup(new ComparedFields(...array_map(static fn(string $name): FieldName => new FieldName($name), $equal)), $this->sort);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($this->equal, false));
    }

    /** @return list<ConditionShape> that all have to be met */
    private static function conditions(?ConditionShape $shape): array
    {
        return match (true) {
            $shape === null => [],
            $shape instanceof EveryShape => $shape->conditions,
            default => [$shape],
        };
    }
}
