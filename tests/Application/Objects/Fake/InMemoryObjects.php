<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Fake;

use App\Application\Objects\Filter\AnyFilter;
use App\Application\Objects\Filter\ComparisonOperator;
use App\Application\Objects\Filter\EveryFilter;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Objects\Filter\FieldPresence;
use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectView;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\RevisionKept;
use App\Domain\Objects\NamedValue;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Type;
use App\Domain\Types\Value\FieldValue;

final class InMemoryObjects implements ObjectReader, ObjectRepository
{
    /** @var list<string> the operation, the type and the revision */
    public array $changes = [];

    /** @var list<string> the number, who made it and the content */
    public array $revisions = [];

    /** @var array<string, DataObject> */
    private array $objects = [];

    public function find(Type $type, ObjectId $id): ?DataObject
    {
        $object = $this->objects[self::key($type, $id)] ?? null;

        return $object === null ? null : clone $object;
    }

    public function save(Type $type, DataObject $object): void
    {
        foreach ($object->releaseEvents() as $event) {
            if ($event instanceof RevisionKept) {
                $this->revisions[] = \sprintf('%d %s %s', $event->revision->number->value, $event->revision->authorship->by->value, $event->revision->content->toJson());
            } else {
                $this->changes[] = \sprintf('%s %s %d', $event instanceof ObjectCreated ? 'create' : 'update', $type->definition->name->value, $object->revision->value);
            }
        }

        $this->objects[self::key($type, $object->id)] = clone $object;
    }

    public function read(ObjectQuery $query): ObjectViews
    {
        $sorted = $query->sort->field;
        $found = array_filter($this->objects, static fn(string $key): bool => str_starts_with($key, $query->type->definition->name->value . ' '), \ARRAY_FILTER_USE_KEY);
        $found = array_filter($found, static function (DataObject $object) use ($query, $sorted): bool {
            $value = $sorted === null ? null : $object->content->valueOf($sorted->name);

            return ($query->filter === null || self::meets($query->filter, $object->content))
                && ($query->id === null || $object->id->value === $query->id->value)
                && ($query->after === null || self::compare($query, [$value, $object->id], [$query->after->value, $query->after->id]) > 0);
        });
        usort($found, static fn(DataObject $one, DataObject $other): int => self::compare(
            $query,
            [$sorted === null ? null : $one->content->valueOf($sorted->name), $one->id],
            [$sorted === null ? null : $other->content->valueOf($sorted->name), $other->id],
        ));

        return new ObjectViews(...array_map(
            static fn(DataObject $object): ObjectView => new ObjectView($object->id, $object->revision, $object->created, $object->changed, $query->fields, self::only($query->fields, $object->content)),
            \array_slice($found, 0, $query->size->value + 1),
        ));
    }

    private static function meets(ObjectFilter $filter, ObjectContent $content): bool
    {
        if ($filter instanceof EveryFilter) {
            return array_all($filter->filters, static fn(ObjectFilter $each): bool => self::meets($each, $content));
        }

        if ($filter instanceof AnyFilter) {
            return array_any($filter->filters, static fn(ObjectFilter $each): bool => self::meets($each, $content));
        }

        if ($filter instanceof FieldPresence) {
            return ($content->valueOf($filter->field->name) !== null) === $filter->present;
        }

        if (!$filter instanceof FieldComparison) {
            throw new \LogicException('A filter of another kind.');
        }

        $value = $content->valueOf($filter->field->name);
        $order = $value === null ? null : self::order($value->toJson(), $filter->value->toJson());

        return $order !== null && match ($filter->operator) {
            ComparisonOperator::Equal => $order === 0,
            ComparisonOperator::NotEqual => $order !== 0,
            ComparisonOperator::Below => $order < 0,
            ComparisonOperator::AtMost => $order <= 0,
            ComparisonOperator::Above => $order > 0,
            ComparisonOperator::AtLeast => $order >= 0,
        };
    }

    private static function order(string|int|float|bool|null $one, string|int|float|bool|null $other): int
    {
        return \is_string($one) && \is_string($other) ? strcmp($one, $other) : $one <=> $other;
    }

    /**
     * @param array{FieldValue|null, ObjectId} $one
     * @param array{FieldValue|null, ObjectId} $other
     */
    private static function compare(ObjectQuery $query, array $one, array $other): int
    {
        if (($one[0] === null) !== ($other[0] === null)) {
            return $one[0] === null ? 1 : -1;
        }

        $order = self::order($one[0]?->toJson(), $other[0]?->toJson());
        $order = $order === 0 ? strcmp($one[1]->value, $other[1]->value) : $order;

        return $query->sort->descending ? -$order : $order;
    }

    private static function only(Fields $fields, ObjectContent $content): ObjectContent
    {
        $values = [];

        foreach ($fields as $field) {
            $value = $content->valueOf($field->name);

            if ($value !== null) {
                $values[] = new NamedValue($field->name, $value);
            }
        }

        return new ObjectContent($fields, ...$values);
    }

    private static function key(Type $type, ObjectId $id): string
    {
        return $type->definition->name->value . ' ' . $id->value;
    }
}
