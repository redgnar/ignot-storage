<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Application\Access\VisibleType;
use App\Application\Objects\UniqueCheck;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\UniqueFields;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** ValueTaken for who does not see everything: no object and no hidden field is named. */
final class ContentInUse extends \RuntimeException
{
    private function __construct(string $message, public readonly ErrorReport $findings)
    {
        parent::__construct($message);
    }

    public static function by(ValueTaken $refusal, VisibleType $type): self
    {
        $findings = [];

        foreach ($refusal->values as $value) {
            $findings[] = self::finding($value->check, $type);
        }

        return new self($refusal->getMessage(), ErrorReport::of(...$findings));
    }

    public static function finding(UniqueCheck $check, VisibleType $type): MappingError
    {
        $seen = array_values(array_filter(iterator_to_array($check->fields), static fn(FieldName $name): bool => $type->type->definition->fields->named($name) !== null));

        return $seen === []
            ? new MappingError(JsonPointer::root(), 'object.value_taken', 'Another object has the same values.')
            : new MappingError(JsonPointer::fromSegments([$seen[0]->value]), 'object.value_taken', \sprintf('Another object has the same %s.', UniqueCheck::named(new UniqueFields(...$seen))));
    }
}
