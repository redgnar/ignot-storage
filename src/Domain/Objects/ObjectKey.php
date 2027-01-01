<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeName;
use App\Domain\Types\Value\ReferenceValue;

/** One object among those of all types. */
final readonly class ObjectKey
{
    public function __construct(public TypeName $type, public ObjectId $id) {}

    /** @return self|null the object that one with this content is deleted with */
    public static function ownerIn(Fields $fields, ObjectContent $content): ?self
    {
        $field = $fields->owner();

        if ($field === null) {
            return null;
        }

        $owner = $content->valueOf($field->name);

        return $owner instanceof ReferenceValue ? new self($field->to, $owner->id) : null;
    }
}
