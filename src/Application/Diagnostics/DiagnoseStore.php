<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

use App\Application\Diagnostics\Advice\AdviseOnType;
use App\Application\Types\ActiveTypes;
use Psr\Clock\ClockInterface;

/** Reads what was counted and noted, and changes nothing. */
final readonly class DiagnoseStore
{
    public function __construct(private ActiveTypes $types, private FindTroubles $findTroubles, private AdviseOnType $advise, private ClockInterface $clock) {}

    public function __invoke(): Diagnosis
    {
        $types = iterator_to_array($this->types, false);

        return new Diagnosis($this->clock->now(), ($this->findTroubles)($types), array_map($this->advise->__invoke(...), $types));
    }
}
