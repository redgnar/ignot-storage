<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\RequestMeasures;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeHistory;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeVersion;

final readonly class MeasuredTypeRepository implements TypeRepository
{
    public function __construct(private TypeRepository $types, private RequestMeasures $measures) {}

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

    public function save(Type $type): void
    {
        $this->types->save($type);
    }

    public function definitionIn(Type $type, TypeVersion $version): TypeDefinition
    {
        return $this->types->definitionIn($type, $version);
    }

    public function history(Type $type): TypeHistory
    {
        return $this->types->history($type);
    }
}
