<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Diagnostics\ForgetTimes;
use App\Application\Metrics\RequestMeasures;
use App\Domain\Objects\Signature;
use App\Domain\Types\Lookup;
use App\Domain\Types\Lookups;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeHistory;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeVersion;

final readonly class MeasuredTypeRepository implements TypeRepository
{
    public function __construct(private TypeRepository $types, private RequestMeasures $measures, private ForgetTimes $forgetTimes) {}

    public function nextId(): TypeId
    {
        return $this->types->nextId();
    }

    public function find(TypeName $name): ?Type
    {
        $type = $this->types->find($name);

        if ($type !== null) {
            $this->measures->sees($name);
        }

        return $type;
    }

    public function save(Type $type, ?Signature $signature = null): void
    {
        $former = $this->types->find($type->definition->name);

        // Before they are saved: when this breaks off, whoever sends them again finds them changed again.
        if ($former !== null && !self::haveTheSameIndexes($former->definition->lookups, $type->definition->lookups)) {
            ($this->forgetTimes)($type);
        }

        $this->types->save($type, $signature);
    }

    public function definitionIn(Type $type, TypeVersion $version): TypeDefinition
    {
        return $this->types->definitionIn($type, $version);
    }

    public function history(Type $type): TypeHistory
    {
        return $this->types->history($type);
    }

    /** In whatever order they were sent. */
    private static function haveTheSameIndexes(Lookups $some, Lookups $others): bool
    {
        return \count($some) === \count($others)
            && array_all(iterator_to_array($some, false), static fn(Lookup $one): bool => array_any(iterator_to_array($others, false), $one->isServedLike(...)));
    }
}
