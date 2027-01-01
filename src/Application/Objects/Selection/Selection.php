<?php

declare(strict_types=1);

namespace App\Application\Objects\Selection;

use App\Application\Access\VisibleType;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Type;

/** What to show of the objects of a type, and of those they are connected with. */
final readonly class Selection
{
    /** @var array<self> of the types whose objects depend on these */
    public array $dependents;

    public Type $type;

    public function __construct(public VisibleType $visible, public SelectedFields $fields, self ...$dependents)
    {
        $this->type = $visible->type;
        $this->dependents = $dependents;
    }

    public static function everything(VisibleType $type): self
    {
        return new self($type, SelectedFields::all($type->type->definition->fields));
    }

    public function opensAny(): bool
    {
        return $this->dependents !== [] || $this->fields->openAny() || $this->fields->haveFacts();
    }

    /** The fields that have to be read. A structure and a list are always read whole. */
    public function fieldsToRead(): Fields
    {
        $read = [];

        foreach ($this->fields as $selected) {
            $read[] = $selected->field;
        }

        // There is no read of no field.
        return $read === [] ? $this->type->definition->fields->first() : new Fields(...$read);
    }
}
