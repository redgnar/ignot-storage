<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

use App\Application\Objects\Filter\AnyFilter;
use App\Application\Objects\Filter\EntryFilter;
use App\Application\Objects\Filter\EveryFilter;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Objects\Filter\FieldPresence;
use App\Application\Objects\Filter\IdFilter;
use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\Filter\TextSearch;
use App\Domain\Types\Field\FieldPath;

/** Leaves the values and the order of a condition out. */
final class ShapeReading
{
    public static function of(ObjectFilter $filter): ConditionShape
    {
        return match (true) {
            $filter instanceof EveryFilter => self::every($filter),
            $filter instanceof AnyFilter => self::any($filter),
            $filter instanceof EntryFilter => new EntryShape($filter->some, self::of($filter->condition)),
            $filter instanceof FieldPresence => new FieldShape(new FieldPath($filter->field->path()), $filter->present ? ComparisonKind::Present : ComparisonKind::Absent),
            $filter instanceof FieldComparison => new FieldShape(new FieldPath($filter->field->path()), ComparisonKind::of($filter->operator)),
            $filter instanceof TextSearch => new FieldShape(new FieldPath($filter->field->path()), $filter->contains ? ComparisonKind::Contains : ComparisonKind::ContainsNot),
            $filter instanceof IdFilter => new IdShape($filter->among),
            default => throw new \LogicException(\sprintf('"%s" has no shape.', $filter::class)),
        };
    }

    private static function every(EveryFilter $filter): ConditionShape
    {
        $shapes = [];

        foreach ($filter->filters as $one) {
            $shape = self::of($one);

            foreach ($shape instanceof EveryShape ? $shape->conditions : [$shape] as $condition) {
                $shapes[$condition->toString()] = $condition;
            }
        }

        ksort($shapes);

        return \count($shapes) === 1 ? reset($shapes) : new EveryShape(...array_values($shapes));
    }

    private static function any(AnyFilter $filter): ConditionShape
    {
        $shapes = [];
        $alternatives = 0;

        foreach ($filter->filters as $one) {
            $shape = self::of($one);

            foreach ($shape instanceof AnyShape ? $shape->conditions : [$shape] as $condition) {
                // One value of many: an index finds them one after the other, and not in the order of another field.
                if ($condition instanceof FieldShape && $condition->kind === ComparisonKind::Equal) {
                    $among = new FieldShape($condition->field, ComparisonKind::Among);

                    if (isset($shapes[$condition->toString()]) || isset($shapes[$among->toString()])) {
                        unset($shapes[$condition->toString()]);
                        $condition = $among;
                    }
                } elseif ($condition instanceof FieldShape && $condition->kind === ComparisonKind::Among) {
                    unset($shapes[new FieldShape($condition->field, ComparisonKind::Equal)->toString()]);
                }

                $shapes[$condition->toString()] = $condition;
                ++$alternatives;
            }
        }

        ksort($shapes);
        $only = \count($shapes) === 1 ? reset($shapes) : null;

        // Two alternatives of one form are still two, unless the form says so itself.
        return $only !== null && ($alternatives === 1 || ($only instanceof FieldShape && $only->kind === ComparisonKind::Among)) ? $only : new AnyShape(...array_values($shapes));
    }
}
