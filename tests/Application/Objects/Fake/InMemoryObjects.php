<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Fake;

use App\Application\Access\VisibleType;
use App\Application\Files\ClaimFiles;
use App\Application\Objects\CheckReferences;
use App\Application\Objects\DeleteTogether;
use App\Application\Objects\DependentIds;
use App\Application\Objects\Filter\AnyFilter;
use App\Application\Objects\Filter\ComparisonOperator;
use App\Application\Objects\Filter\EntryFilter;
use App\Application\Objects\Filter\EveryFilter;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Objects\Filter\FieldPresence;
use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\Filter\TextSearch;
use App\Application\Objects\LocatedField;
use App\Application\Objects\LockingOrder;
use App\Application\Objects\LockObjects;
use App\Application\Objects\ObjectPresence;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectView;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\PointingField;
use App\Application\Objects\PointingFields;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\Port\ReferenceTargets;
use App\Application\Objects\Port\ReferrerReader;
use App\Application\Objects\Port\TypeLinkReader;
use App\Application\Objects\Port\ValueHolders;
use App\Application\Objects\SaveObject;
use App\Application\Objects\SaveObjects;
use App\Application\Objects\TypeLink;
use App\Application\Objects\TypeLinks;
use App\Application\Objects\UniqueCheck;
use App\Application\Objects\UniqueChecks;
use App\Application\Types\GetType;
use App\Domain\Files\FileIds;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectDeleted;
use App\Domain\Objects\Event\ObjectErased;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\UniqueFields;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\FoldedText;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\ReferenceValue;
use App\Domain\Types\Value\SimpleValue;
use App\Domain\Types\Value\StructureValue;
use App\Domain\Types\Value\TextValue;
use App\Tests\Application\Files\Fake\InMemoryFiles;
use App\Tests\Application\Types\Fake\InMemoryTypes;

final class InMemoryObjects implements ObjectReader, ObjectRegistry, ObjectSnapshot, ObjectRepository, ReferenceTargets, ReferrerReader, TypeLinkReader, ValueHolders
{
    /** @var list<string> the operation, the type and the revision */
    public array $changes = [];

    /** @var list<int> how many files each read asked for */
    public array $fileReads = [];

    /** @var list<UniqueCheck> that an index makes, and the definition does not know */
    public array $unfinished = [];

    private InMemoryFiles $files;

    /** @var array<string, DataObject> */
    private array $objects = [];

    /** @var array<string, ObjectId> of each object that has one, or had until it was deleted */
    private array $owners = [];

    /** @var array<string, Type> */
    private array $known = [];

    /** @var array<string, Type> of each object */
    private array $types = [];

    public function find(Type $type, ObjectId $id): ?DataObject
    {
        $object = $this->objects[self::key($type, $id)] ?? null;

        return $object === null ? null : clone $object;
    }

    public function lock(Type $type, ObjectIds $ids, bool $toDelete): void {}

    public function save(Type $type, DataObject $object): void
    {
        foreach ($object->releaseEvents() as $event) {
            $this->changes[] = \sprintf('%s %s %d', match (true) {
                $event instanceof ObjectCreated => 'create',
                $event instanceof ObjectDeleted => 'delete',
                $event instanceof ObjectErased => 'erase',
                default => 'update',
            }, $type->definition->name->value, $object->revision->value);
        }

        $this->objects[self::key($type, $object->id)] = clone $object;
        $this->types[self::key($type, $object->id)] = $type;
        $owner = $type->definition->fields->owner();
        $value = $owner === null ? null : $object->content?->valueOf($owner->name);

        if ($value instanceof ReferenceValue) {
            $this->owners[self::key($type, $object->id)] = $value->id;
        }
    }

    public function saveAll(ChangedObjects $objects): int
    {
        $changes = 0;
        foreach ($objects as $changed) {
            $object = $changed->object();

            if ($object !== null) {
                $before = \count($this->changes);
                $this->save($changed->type, $object);
                $changes += \count($this->changes) > $before ? 1 : 0;
            }
        }

        return $changes;
    }

    public function hold(TypeName $type, ObjectIds $ids): ObjectIds
    {
        return new ObjectIds(...array_filter(iterator_to_array($ids), fn(ObjectId $id): bool => ($this->objects[$type->value . ' ' . $id->value] ?? null)?->content !== null));
    }

    public function there(TypeName $type, ObjectIds $ids): ObjectIds
    {
        return $this->hold($type, $ids);
    }

    public function presence(VisibleType $type, ObjectId $id): ObjectPresence
    {
        $object = $this->objects[self::key($type->type, $id)] ?? null;

        if ($type->rows !== null && ($object?->content === null || !self::meets($type->rows, $object->content))) {
            return ObjectPresence::Never;
        }

        return $object === null ? ObjectPresence::Never : ($object->content === null ? ObjectPresence::Deleted : ObjectPresence::There);
    }

    public function visible(VisibleType $type, ObjectIds $ids): ObjectIds
    {
        return new ObjectIds(...array_filter(iterator_to_array($ids, false), fn(ObjectId $id): bool => $this->presence($type, $id) === ObjectPresence::There));
    }

    public function saving(InMemoryFiles $files = new InMemoryFiles()): SaveObject
    {
        return new SaveObject($this->savingMany($files), $this);
    }

    public function savingMany(InMemoryFiles $files = new InMemoryFiles()): SaveObjects
    {
        $this->files = $files;
        $files->objects = $this;

        return new SaveObjects($this, new CheckReferences($this, new LockingOrder($this)), new ClaimFiles($files), $files);
    }

    public function deleting(InMemoryTypes $types, InMemoryFiles $files = new InMemoryFiles()): DeleteTogether
    {
        $getType = new GetType($types);

        return new DeleteTogether($getType, $this, $this, new NoFormerOwners(), $files, new LockObjects($getType, $this, $this, new LockingOrder($this)), new ForgottenDeletions());
    }

    public function links(): TypeLinks
    {
        $links = [];

        foreach ([...array_values($this->types), ...array_values($this->known)] as $type) {
            foreach (LocatedField::all($type->definition->fields) as $located) {
                if ($located->field instanceof ReferenceField) {
                    $links[] = new TypeLink($type->definition->name, $located->field->to);
                }
            }
        }

        return new TypeLinks(...$links);
    }

    public function checks(Type $type): UniqueChecks
    {
        return new UniqueChecks(...UniqueChecks::of($type->definition), ...$this->unfinished);
    }

    public function holder(Type $type, ObjectId $id, ObjectContent $content, UniqueFields $fields): ?ObjectId
    {
        $check = new UniqueCheck($fields);
        $values = $check->valuesOf($content);

        foreach ($this->objects as $key => $object) {
            if ($values !== null && $object->content !== null && $object->id->value !== $id->value && $this->types[$key]->id->value === $type->id->value && $check->valuesOf($object->content) === $values) {
                return $object->id;
            }
        }

        return null;
    }

    /** A type is known with its first object, or from here. */
    public function know(Type $type): void
    {
        $this->known[$type->definition->name->value] = $type;
    }

    public function fields(TypeName $target): PointingFields
    {
        $fields = [];

        foreach ([...array_values($this->types), ...array_values($this->known)] as $type) {
            foreach (LocatedField::all($type->definition->fields) as $located) {
                if ($located->field instanceof ReferenceField && $located->field->to->value === $target->value) {
                    $fields[$type->definition->name->value . ' ' . $located->path()] = new PointingField($type, $located, $located->field->onDelete);
                }
            }
        }

        return new PointingFields(...array_values($fields));
    }

    public function heldFields(TypeName $target): PointingFields
    {
        return $this->fields($target);
    }

    public function pointing(PointingField $field, ObjectIds $targets, int $limit): ObjectIds
    {
        $found = [];

        foreach ($this->objects as $key => $object) {
            foreach ($object->content === null ? [] : ObjectReferences::in($this->types[$key]->definition->fields, $object->content) as $reference) {
                $path = strtr((string) preg_replace('~/\d+~', '', substr($reference->at->toString(), 1)), '/', '.');

                if ($this->types[$key]->id->value === $field->type->id->value && $path === $field->field->path() && $targets->has($reference->id)) {
                    $found[] = $object->id;
                }
            }
        }

        return new ObjectIds(...$found)->first($limit);
    }

    public function dependents(PointingField $field, ObjectIds $owners, bool $deletedToo, int $limit): ObjectIds
    {
        $found = [];

        foreach ($this->owners as $key => $owner) {
            $object = $this->objects[$key];

            if ($this->types[$key]->id->value === $field->type->id->value && $owners->has($owner) && !($deletedToo ? $object->erased : $object->content === null)) {
                $found[] = $object->id;
            }
        }

        return new ObjectIds(...$found)->first($limit);
    }

    public function read(ObjectQuery $query): ObjectViews
    {
        $sorted = $query->sort->field;
        $found = [];

        foreach ($this->objects as $key => $object) {
            if ($object->content !== null && str_starts_with($key, $query->type->definition->name->value . ' ')) {
                $found[] = new ObjectView($object->id, $object->revision, $object->created, $object->changed, $query->fields, $object->content);
            }
        }

        $found = array_filter($found, static function (ObjectView $object) use ($query, $sorted): bool {
            $value = $sorted === null ? null : $sorted->valueIn($object->content);

            return ($query->filter === null || self::meets($query->filter, $object->content))
                && ($query->rows === null || self::meets($query->rows, $object->content))
                && ($query->ids === null || $query->ids->has($object->id))
                && ($query->after === null || self::compare($query, [$value, $object->id], [$query->after->value, $query->after->id]) > 0);
        });
        usort($found, static fn(ObjectView $one, ObjectView $other): int => self::compare(
            $query,
            [$sorted === null ? null : $sorted->valueIn($one->content), $one->id],
            [$sorted === null ? null : $sorted->valueIn($other->content), $other->id],
        ));

        return new ObjectViews($query->size !== null && \count($found) > $query->size->value, ...array_map(
            static fn(ObjectView $object): ObjectView => new ObjectView($object->id, $object->revision, $object->created, $object->changed, $query->fields, ObjectContentParser::shown($query->fields, $object->content->toJson())),
            \array_slice($found, 0, $query->size?->value),
        ));
    }

    public function snapshot(\Closure $work): mixed
    {
        return $work($this);
    }

    public function ids(ObjectQuery $query): ObjectIds
    {
        return new ObjectIds(...array_map(static fn(ObjectView $object): ObjectId => $object->id, iterator_to_array($this->read($query), false)));
    }

    public function firstDependents(VisibleType $type, ObjectIds $owners, int $each): DependentIds
    {
        $dependents = new DependentIds();

        foreach ($owners as $owner) {
            $ids = [];

            foreach ($this->objects as $key => $object) {
                if ($this->types[$key]->id->value === $type->type->id->value && ($this->owners[$key] ?? null)?->value === $owner->value && $object->content !== null && ($type->rows === null || self::meets($type->rows, $object->content))) {
                    $ids[] = $object->id;
                }
            }

            foreach (new ObjectIds(...$ids)->first($each) as $id) {
                $dependents->add($owner, $id);
            }
        }

        return $dependents;
    }

    public function files(Type $type, FileIds $ids): StoredFiles
    {
        $this->fileReads[] = \count($ids);

        return $this->files->findAll($type, $ids);
    }

    /** @param FieldValue|null $entry of the list a condition is about */
    private static function meets(ObjectFilter $filter, ObjectContent $content, ?FieldValue $entry = null): bool
    {
        if ($filter instanceof EveryFilter) {
            return array_all($filter->filters, static fn(ObjectFilter $each): bool => self::meets($each, $content, $entry));
        }

        if ($filter instanceof AnyFilter) {
            return array_any($filter->filters, static fn(ObjectFilter $each): bool => self::meets($each, $content, $entry));
        }

        if ($filter instanceof EntryFilter) {
            $list = $content->valueOf($filter->list->name);

            return array_any($list instanceof ListValue ? $list->entries : [], static fn(FieldValue $each): bool => self::meets($filter->condition, $content, $each)) === $filter->some;
        }

        if ($filter instanceof FieldPresence) {
            return (self::value($filter->field, $content, $entry) !== null) === $filter->present;
        }

        if ($filter instanceof TextSearch) {
            $text = self::value($filter->field, $content, $entry);

            return ($text instanceof TextValue && str_contains(new FoldedText($text)->value, $filter->part->value)) === $filter->contains;
        }

        if (!$filter instanceof FieldComparison) {
            throw new \LogicException('A filter of another kind.');
        }

        $value = self::value($filter->field, $content, $entry);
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

    private static function value(LocatedField $field, ObjectContent $content, ?FieldValue $entry): ?SimpleValue
    {
        $value = $entry instanceof StructureValue ? $entry->values->of($field->field->name) : ($entry ?? $field->valueIn($content));

        return $value instanceof SimpleValue ? $value : null;
    }

    private static function order(string|int|float|bool|null $one, string|int|float|bool|null $other): int
    {
        return \is_string($one) && \is_string($other) ? strcmp($one, $other) : $one <=> $other;
    }

    /**
     * @param array{SimpleValue|null, ObjectId} $one
     * @param array{SimpleValue|null, ObjectId} $other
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

    private static function key(Type $type, ObjectId $id): string
    {
        return $type->definition->name->value . ' ' . $id->value;
    }
}
