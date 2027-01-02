<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Access\WritableType;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeDefinitionParser;

/** The definition of a type as somebody sees it. */
final readonly class VisibleDefinition
{
    private const int FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private TypeDefinitionParser $definitions) {}

    public function write(WritableType $type): string
    {
        $definition = $type->visible->type->definition;
        /** @var \stdClass&object{fields: list<\stdClass>} $document */
        $document = json_decode($this->definitions->write($definition->showing(self::withoutMasks($definition->fields))), flags: self::FLAGS);
        self::mark($type, $definition->fields, $document->fields, false);

        return json_encode($document, self::FLAGS);
    }

    private static function withoutMasks(Fields $fields): Fields
    {
        return new Fields(...array_map(static function (Field $field): Field {
            $field = $field instanceof MaskedField ? $field->field : $field;

            return match (true) {
                $field instanceof StructureField => $field->showing(self::withoutMasks($field->fields)),
                $field instanceof ListField && $field->of instanceof StructureField => $field->showing(self::withoutMasks($field->of->fields)),
                default => $field,
            };
        }, iterator_to_array($fields)));
    }

    /**
     * A reference to a type that does not exist for who reads still shows that it points at something, and not at what.
     *
     * @param array<\stdClass> $documents of the same fields
     * @param bool $within whether they are in something that is masked
     */
    private static function mark(WritableType $type, Fields $fields, array $documents, bool $within, string $path = ''): void
    {
        foreach ($fields as $index => $field) {
            $document = $documents[$index];
            $masked = $field instanceof MaskedField;

            if ($type->isWritable(new FieldPath($path . $field->name->value))) {
                $document->writable = true;
            }

            if ($masked) {
                $document->masked = true;
                $field = $field->field;
            }

            $holds = $field instanceof ListField ? $field->of : $field;
            /** @var \stdClass&object{fields?: list<\stdClass>} $inside */
            $inside = $field instanceof ListField ? $document->of : $document;

            if ($masked || $within) {
                unset($inside->filterable, $inside->searchable);
            }

            if ($holds instanceof ReferenceField && !$type->visible->knows($holds->to)) {
                unset($inside->to);
            }

            if ($holds instanceof StructureField) {
                self::mark($type, $holds->fields, $inside->fields ?? [], $masked || $within, $path . $field->name->value . '.');
            }
        }
    }
}
