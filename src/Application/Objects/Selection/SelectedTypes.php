<?php

declare(strict_types=1);

namespace App\Application\Objects\Selection;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\PointingField;
use App\Application\Objects\Port\PointingFieldReader;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\TypeName;

/** The types of one selection, each of them read once. */
final class SelectedTypes
{
    /** @var array<string, VisibleType|null> */
    private array $types = [];

    /** @var array<string, array<string, PointingField>> */
    private array $dependents = [];

    public function __construct(private readonly Reader $reader, private readonly VisibleTypes $visible, private readonly PointingFieldReader $pointing) {}

    /**
     * @return VisibleType|null null when it does not exist for who reads
     *
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function named(TypeName $name): ?VisibleType
    {
        if (!\array_key_exists($name->value, $this->types)) {
            try {
                $this->types[$name->value] = $this->visible->find($this->reader, $name);
            } catch (TypeNotFound) {
                $this->types[$name->value] = null;
            }
        }

        return $this->types[$name->value];
    }

    /**
     * The type of this name whose objects depend on those of another.
     *
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function dependent(string $name, TypeName $on): ?VisibleType
    {
        if (!isset($this->dependents[$on->value])) {
            $this->dependents[$on->value] = [];

            foreach ($this->pointing->fields($on) as $field) {
                if ($field->onDelete === OnDelete::Cascade) {
                    $this->dependents[$on->value][$field->type->definition->name->value] = $field;
                }
            }
        }

        $field = $this->dependents[$on->value][$name] ?? null;

        return $field === null ? null : $this->visible->through($this->reader, $field);
    }
}
