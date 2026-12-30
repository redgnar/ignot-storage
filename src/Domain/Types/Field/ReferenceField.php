<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;
use App\Domain\Types\Value\ReferenceValue;
use Ingot\Attribute\Name as Key;
use Ingot\Tree\JsonNode;

/** Points at an object of one type. It is always filterable, so that what points at an object can be found. */
final class ReferenceField extends SimpleField
{
    public function __construct(
        FieldName $name,
        Classification $classification,
        Description $description,
        public readonly TypeName $to,
        bool $required = false,
        bool $filterable = true,
        #[Key('on_delete')]
        public readonly OnDelete $onDelete = OnDelete::Refuse,
    ) {
        if (!$filterable) {
            throw new ValueNotValid('A reference is always filterable.');
        }

        if ($required === ($onDelete === OnDelete::Clear) && $onDelete !== OnDelete::Refuse) {
            throw new ValueNotValid('A reference that can be cleared is optional, and one that cascades is required.');
        }

        parent::__construct($name, $classification, $description, $required, $filterable);
    }

    public function read(JsonNode $json): ReferenceValue
    {
        return ReferenceValue::read($json->string(), $this->to);
    }

    public function characters(): int
    {
        return ReferenceValue::LENGTH;
    }
}
