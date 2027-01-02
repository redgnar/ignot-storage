<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Objects\LocatedField;
use App\Application\Objects\PointingField;
use App\Application\Objects\PointingFields;
use App\Application\Objects\Port\PointingFieldReader;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeHistory;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeVersion;

/** The types of the store with some of them as they would be. Nothing of it is saved. */
final class PlannedTypes implements PointingFieldReader, TypeRepository
{
    /** @var array<string, Type> */
    private array $planned = [];

    /** @var array<string, PointingFields> */
    private array $pointing = [];

    /** @var array<string, Type|null> */
    private array $found = [];

    public function __construct(private readonly TypeRepository $types, private readonly PointingFieldReader $pointingFields) {}

    public function plan(Type $type): void
    {
        $this->planned[$type->definition->name->value] = $type;
    }

    public function nextId(): TypeId
    {
        return $this->types->nextId();
    }

    public function find(TypeName $name): ?Type
    {
        return $this->planned[$name->value] ?? ($this->found[$name->value] ??= $this->types->find($name));
    }

    public function fields(TypeName $target): PointingFields
    {
        $this->pointing[$target->value] ??= $this->pointingFields->fields($target);
        $fields = array_filter(iterator_to_array($this->pointing[$target->value]), fn(PointingField $one): bool => !isset($this->planned[$one->type->definition->name->value]));

        foreach ($this->planned as $type) {
            foreach (LocatedField::all($type->definition->fields) as $located) {
                if ($located->field instanceof ReferenceField && $located->field->to->value === $target->value) {
                    $fields[] = new PointingField($type, $located, $located->field->onDelete);
                }
            }
        }

        return new PointingFields(...$fields);
    }

    public function definitionIn(Type $type, TypeVersion $version): TypeDefinition
    {
        return $this->types->definitionIn($type, $version);
    }

    public function history(Type $type): TypeHistory
    {
        return $this->types->history($type);
    }

    public function save(Type $type): never
    {
        throw new \LogicException('A plan changes nothing.');
    }
}
