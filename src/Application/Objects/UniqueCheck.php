<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\UniqueFields;
use App\Domain\Types\Value\SimpleValue;

/** Fields that no two objects may have the same values in. */
final readonly class UniqueCheck
{
    /** @param bool $isOfAnotherDefinition whether the definition of the type does not say that they are unique */
    public function __construct(public UniqueFields $fields, public bool $isOfAnotherDefinition = false) {}

    /** @return string|null the same one for the same values, and null when one of the fields has none, which is not compared */
    public function valuesOf(ObjectContent $content): ?string
    {
        $values = [];

        foreach ($this->fields as $name) {
            $value = $content->valueOf($name);

            if (!$value instanceof SimpleValue) {
                return null;
            }

            $json = $value->toJson();
            // A negative zero is the same number, and written differently.
            $values[] = $json === 0.0 ? 0.0 : $json;
        }

        return json_encode($values, \JSON_THROW_ON_ERROR);
    }

    /** Such as: value in "number", or: values in "unit" and "file_number". */
    public static function named(UniqueFields $fields): string
    {
        $names = array_map(static fn(FieldName $name): string => \sprintf('"%s"', $name->value), iterator_to_array($fields));
        $last = array_pop($names);

        return $names === [] ? 'value in ' . $last : \sprintf('values in %s and %s', implode(', ', $names), $last);
    }
}
