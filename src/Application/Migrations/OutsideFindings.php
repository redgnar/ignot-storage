<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use Ingot\Error\MappingError;

/** What is wrong with objects beside what their content says, by their ids. */
final class OutsideFindings
{
    /** @var array<string, list<MappingError>> */
    private array $findings = [];

    public function add(string $id, MappingError $finding): void
    {
        $this->findings[$id][] = $finding;
    }

    /** @return list<MappingError> */
    public function of(string $id): array
    {
        return $this->findings[$id] ?? [];
    }
}
