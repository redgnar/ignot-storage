<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Objects\LocatedField;
use App\Application\Objects\PointingField;
use App\Application\Objects\PointingFields;
use App\Application\Objects\Port\PointingFieldReader;
use App\Domain\Objects\Signature;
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

    /** @var array<string, array<string, list<PointingField>>> the fields of planned types, by the types they point at and their own */
    private array $pointers = [];

    /** @var array<string, PointingFields> of the store */
    private array $pointing = [];

    /** @var array<string, Type|null> */
    private array $found = [];

    public function __construct(private readonly TypeRepository $types, private readonly PointingFieldReader $pointingFields) {}

    public function plan(Type $type): void
    {
        $name = $type->definition->name->value;

        foreach ($this->pointers as $target => $own) {
            unset($this->pointers[$target][$name]);
        }

        foreach (LocatedField::all($type->definition->fields) as $located) {
            if ($located->field instanceof ReferenceField) {
                $this->pointers[$located->field->to->value][$name][] = new PointingField($type, $located, $located->field->onDelete);
            }
        }

        $this->planned[$name] = $type;
    }

    public function nextId(): TypeId
    {
        return $this->types->nextId();
    }

    public function find(TypeName $name): ?Type
    {
        if (!\array_key_exists($name->value, $this->found)) {
            $this->found[$name->value] = isset($this->planned[$name->value]) ? null : $this->types->find($name);
        }

        return $this->planned[$name->value] ?? $this->found[$name->value];
    }

    public function fields(TypeName $target): PointingFields
    {
        $this->pointing[$target->value] ??= $this->pointingFields->fields($target);
        $fields = array_filter(iterator_to_array($this->pointing[$target->value]), fn(PointingField $one): bool => !isset($this->planned[$one->type->definition->name->value]));

        foreach ($this->pointers[$target->value] ?? [] as $own) {
            array_push($fields, ...$own);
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

    public function save(Type $type, ?Signature $signature = null): never
    {
        throw new \LogicException('A plan changes nothing.');
    }
}
