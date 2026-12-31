<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\NamedValue;

final readonly class ObjectContent
{
    /** Structures, lists and their entries count too. */
    public const int MAX_VALUES = 50_000;

    /** As JSON. One text of the highest length fits, and twice as much fits in one packet of MariaDB: quotes are escaped. */
    public const int MAX_BYTES = 4 * 1024 * 1024;

    public FieldValues $values;

    /** @param Fields|null $fields null when nothing is seen of them */
    public function __construct(?Fields $fields, NamedValue ...$values)
    {
        $this->values = new FieldValues($fields, ...$values);
    }

    public function valueOf(FieldName $field): ?FieldValue
    {
        return $this->values->of($field);
    }

    public function equals(self $other): bool
    {
        return $this->fieldsChangedSince($other)->areNone();
    }

    /** @param self|null $before null for content that is the first one */
    public function fieldsChangedSince(?self $before): FieldNames
    {
        return $this->values->changedSince($before?->values);
    }

    /** A document that is read back as the same content. Fields without a value are left out. */
    public function toJson(): string
    {
        return json_encode(
            $this->values->toJson(),
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_LINE_TERMINATORS | \JSON_UNESCAPED_SLASHES,
        );
    }
}
