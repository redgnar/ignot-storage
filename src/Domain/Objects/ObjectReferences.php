<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\ReferenceValue;
use App\Domain\Types\Value\StructureValue;
use Ingot\JsonPointer;

/** @implements \IteratorAggregate<array-key, ObjectReference> */
final readonly class ObjectReferences implements \IteratorAggregate
{
    /** @var array<ObjectReference> */
    private array $references;

    public function __construct(ObjectReference ...$references)
    {
        $this->references = $references;
    }

    public static function in(Fields $fields, ObjectContent $content): self
    {
        return new self(...self::found($fields, $content->values, JsonPointer::root()));
    }

    /** What they point at. */
    public function targets(): ObjectKeys
    {
        return new ObjectKeys(...array_map(static fn(ObjectReference $reference): ObjectKey => new ObjectKey($reference->to, $reference->id), $this->references));
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->references);
    }

    /** @return \Generator<int, ObjectReference> */
    private static function found(Fields $fields, FieldValues $values, JsonPointer $within): \Generator
    {
        foreach ($fields as $field) {
            yield from self::at($field, $values->of($field->name), $within->append($field->name->value));
        }
    }

    /** @return \Generator<int, ObjectReference> */
    private static function at(Field $field, ?FieldValue $value, JsonPointer $at): \Generator
    {
        if ($field instanceof ReferenceField && $value instanceof ReferenceValue) {
            yield new ObjectReference($field->to, $value->id, $at);
        } elseif ($field instanceof StructureField && $value instanceof StructureValue) {
            yield from self::found($field->fields, $value->values, $at);
        } elseif ($field instanceof ListField && $value instanceof ListValue) {
            foreach ($value->entries as $position => $entry) {
                yield from self::at($field->of, $entry, $at->append($position));
            }
        }
    }
}
