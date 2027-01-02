<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\Change\DefinitionComparison;
use App\Domain\Types\Change\Differences;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Lookup;
use App\Domain\Types\Lookups;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeId;

/** A type as the directory wants it, beside what the store has. */
final readonly class WantedType
{
    /**
     * @param TypeDefinition $definition with the lookups it is to have
     * @param Type|null $current null when the store has none, or nobody finished it
     * @param bool $isTheFile whether the file has the same lookups
     */
    private function __construct(public DefinitionPath $file, public TypeDefinition $definition, public ?Type $current, public bool $isTheFile, public bool $losesLookups) {}

    /** @param bool $decidesLookups whether the file says itself which lookups there are */
    public static function of(DefinitionPath $file, TypeDefinition $sent, bool $decidesLookups, ?Type $current): self
    {
        $current = $current?->isActive() === true ? $current : null;

        if ($current === null || $decidesLookups) {
            return new self($file, $sent, $current, true, false);
        }

        $lookups = array_filter(iterator_to_array($current->definition->lookups), static function (Lookup $lookup) use ($sent): bool {
            try {
                new Lookups($lookup)->checkAgainst($sent->fields);

                return true;
            } catch (ValueNotValid) {
                return false;
            }
        });

        return new self($file, $sent->withLookups(new Lookups(...$lookups)), $current, $lookups === [], \count($lookups) < \count($current->definition->lookups));
    }

    public function differences(): Differences
    {
        return $this->current === null ? new Differences() : DefinitionComparison::of($this->current->definition, $this->definition);
    }

    /** @param TypeId $id of a type that is new */
    public function done(TypeId $id, \DateTimeImmutable $now): Type
    {
        if ($this->current === null) {
            $type = Type::define($id, $this->definition, $now);
            $type->activate();

            return $type;
        }

        $type = clone $this->current;

        if (\count($this->differences()->needingMigration()) > 0) {
            $type->migrateTo($this->definition, new FieldSuccession(), $now);
        } elseif ($type->migration === null) {
            $type->change($this->definition, $now);
        }

        return $type;
    }
}
