<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\FileValue;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\StructureValue;
use Ingot\JsonPointer;

/** @implements \IteratorAggregate<array-key, ObjectFile> */
final readonly class ObjectFiles implements \IteratorAggregate
{
    /** @var array<ObjectFile> */
    private array $files;

    public function __construct(ObjectFile ...$files)
    {
        $this->files = $files;
    }

    public static function in(Fields $fields, ObjectContent $content): self
    {
        return new self(...self::found($fields, $content->values, JsonPointer::root(), ''));
    }

    public function ids(): FileIds
    {
        return new FileIds(...array_map(static fn(ObjectFile $file): FileId => $file->id, $this->files));
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->files);
    }

    /**
     * @param string $part the beginning of the paths of these fields
     *
     * @return \Generator<int, ObjectFile>
     */
    private static function found(Fields $fields, FieldValues $values, JsonPointer $within, string $part): \Generator
    {
        foreach ($fields as $field) {
            $value = $values->of($field->name);
            $at = $within->append($field->name->value);
            $path = $part . $field->name->value;

            if ($value instanceof FileValue) {
                yield new ObjectFile($value->id, new FieldPath($path), $at);
            } elseif ($field instanceof StructureField && $value instanceof StructureValue) {
                yield from self::found($field->fields, $value->values, $at, $path . '.');
            } elseif ($field instanceof ListField && $value instanceof ListValue) {
                foreach ($value->entries as $position => $entry) {
                    if ($entry instanceof FileValue) {
                        yield new ObjectFile($entry->id, new FieldPath($path), $at->append($position));
                    } elseif ($entry instanceof StructureValue) {
                        yield from self::found($field->fields(), $entry->values, $at->append($position), $path . '.');
                    }
                }
            }
        }
    }
}
