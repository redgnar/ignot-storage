<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics\Fake;

use App\Application\Diagnostics\ListTallies;
use App\Application\Diagnostics\ListTally;
use App\Application\Diagnostics\Port\ListStatistics;
use App\Domain\Types\Type;

final class KeptListStatistics implements ListStatistics
{
    /** @var list<array<string, int>> the calls of each shape, for every time they were written */
    public array $written = [];

    /** @var list<list<string>> the types of which shapes were left out */
    public array $leftOut = [];

    /** @var list<array{string, int, int}> */
    public array $tidied = [];

    /** @var list<string> the types whose times were forgotten */
    public array $forgotten = [];

    public bool|\Exception $answer = true;

    /** @var list<ListTally> of the last time */
    public array $last = [];

    /** @return array<string, int> */
    public function written(int $time): array
    {
        return $this->written[$time] ?? [];
    }

    public function times(): int
    {
        return \count($this->written);
    }

    public function add(ListTallies $tallies, ListTallies $leftOut): bool
    {
        if ($this->answer instanceof \Exception) {
            throw $this->answer;
        }

        if ($this->answer) {
            $this->last = iterator_to_array($tallies, false);
            $this->written[] = array_combine(array_map(static fn(ListTally $one): string => $one->shape->toString(), $this->last), array_map(static fn(ListTally $one): int => $one->calls, $this->last));
            $this->leftOut[] = array_map(static fn(ListTally $one): string => $one->type->value, iterator_to_array($leftOut, false));
        }

        return $this->answer;
    }

    public function forgetTimes(Type $type, \DateTimeImmutable $now): void
    {
        $this->forgotten[] = $type->definition->name->value;
    }

    public function tidy(\DateTimeImmutable $now, int $days, int $most): void
    {
        $this->tidied[] = [$now->format('H:i:s'), $days, $most];
    }
}
