<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\Port\TablesInspector;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\Migrations;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;

/** Compares the tables of every type with its definition, looks for migrations that wait for somebody, and changes nothing. */
final readonly class CheckTypes
{
    public function __construct(private TablesInspector $inspector, private DefinitionLock $lock, private TypeRepository $types, private MigrationRepository $migrations) {}

    /** @return \Generator<int, CheckedType> */
    public function __invoke(): \Generator
    {
        $together = $this->inspector->together();

        foreach ($this->inspector->names() as $name) {
            yield new CheckedType($name, $this->look($together, $name) ?? $this->check($name), $this->blocked($name));
        }
    }

    /** @return TablesFindings|null null when it has to be looked at with nobody changing it */
    private function look(TablesInspector $together, TypeName $name): ?TablesFindings
    {
        $type = $this->types->find($name);
        $findings = $type === null ? null : $together->inspect($name, $type, $this->migrations->ofType($type));

        return $findings !== null && \count($findings) === 0 ? $findings : null;
    }

    private function blocked(TypeName $name): ?Migration
    {
        $type = $this->types->find($name);

        foreach ($type === null ? [] : $this->migrations->ofType($type) as $migration) {
            if ($migration->state === MigrationState::Blocked) {
                return $migration;
            }
        }

        return null;
    }

    private function check(TypeName $name): ?TablesFindings
    {
        $findings = null;

        try {
            // The tables of a type that is changed now are between two definitions.
            $this->lock->holdForLong(function () use ($name, &$findings): void {
                $type = $this->types->find($name);
                $findings = $this->inspector->inspect($name, $type, $type === null ? new Migrations() : $this->migrations->ofType($type));
            });
        } catch (DefinitionLockTaken) {
        }

        return $findings;
    }
}
