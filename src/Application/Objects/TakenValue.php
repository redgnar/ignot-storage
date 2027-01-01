<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\UniqueFields;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Another object has the same values in fields that are unique together. */
final readonly class TakenValue
{
    /** @param bool $isOfAnotherDefinition whether the definition of the type does not say that they are unique */
    public function __construct(public UniqueFields $fields, public ObjectId $holder, private bool $isOfAnotherDefinition = false) {}

    /** At the first of the fields, in the content of the object. */
    public function finding(): MappingError
    {
        return new MappingError(
            JsonPointer::fromSegments([$this->fields->first()->value]),
            'object.value_taken',
            \sprintf('The object "%s" has the same %s.', $this->holder->value, self::named($this->fields))
                . ($this->isOfAnotherDefinition ? ' That is refused because of a change of the type that is not finished.' : ''),
        );
    }

    /** Such as: value in "number", or: values in "unit" and "file_number". */
    public static function named(UniqueFields $fields): string
    {
        $names = array_map(static fn(FieldName $name): string => \sprintf('"%s"', $name->value), iterator_to_array($fields));
        $last = array_pop($names);

        return $names === [] ? 'value in ' . $last : \sprintf('values in %s and %s', implode(', ', $names), $last);
    }
}
