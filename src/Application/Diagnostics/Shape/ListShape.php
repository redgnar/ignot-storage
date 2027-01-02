<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

use App\Application\Objects\ObjectQuery;
use App\Domain\Types\Field\FieldPath;

/** What a list compares and how it is sorted, without any value. */
final readonly class ListShape
{
    /**
     * @param ConditionShape|null $filter what whoever asked wanted
     * @param ConditionShape|null $profile what the profile adds, which can name fields that are hidden from whoever asked
     * @param FieldPath|null $sort null for the order of the ids
     */
    public function __construct(public ?ConditionShape $filter, public ?ConditionShape $profile, public ?FieldPath $sort, public bool $descending) {}

    public static function of(ObjectQuery $query): self
    {
        return new self(
            $query->filter === null ? null : ShapeReading::of($query->filter),
            $query->rows === null ? null : ShapeReading::of($query->rows),
            $query->sort->field === null ? null : new FieldPath($query->sort->field->path()),
            $query->sort->descending,
        );
    }

    public function key(): string
    {
        return \sprintf("%s\n%s\n%s", $this->filter?->toString() ?? '', $this->profile?->toString() ?? '', $this->order());
    }

    /** Says that there is a condition of a profile, and not which. */
    public function toString(): string
    {
        return \sprintf('%s, sort %s%s', $this->filter?->toString() ?? 'no filter', $this->order(), $this->profile === null ? '' : ', with the condition of a profile');
    }

    /** The field, with a minus when the greatest comes first. */
    public function order(): string
    {
        return ($this->descending ? '-' : '') . ($this->sort->value ?? 'id');
    }
}
