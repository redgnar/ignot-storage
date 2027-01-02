<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;

/** @implements \IteratorAggregate<int, DefinitionFinding> */
final readonly class DefinitionFindings implements \Countable, \IteratorAggregate
{
    /** A short file can hold very many. */
    public const int MAX_OF_A_FILE = 100;

    /** @var list<DefinitionFinding> */
    private array $all;

    public function __construct(DefinitionFinding ...$all)
    {
        $this->all = array_values($all);
    }

    public static function at(DefinitionPath $file, ErrorReport $report): self
    {
        return new self(...array_map(static fn(MappingError $one): DefinitionFinding => new DefinitionFinding($file, $one), \array_slice($report->errors, 0, self::MAX_OF_A_FILE)));
    }

    public function and(self ...$others): self
    {
        return new self(...$this->all, ...array_merge(...array_map(static fn(self $one): array => $one->all, array_values($others))));
    }

    /** Those of the files that none of the others is about. */
    public function notAbout(self $others): self
    {
        $files = array_map(static fn(DefinitionFinding $one): string => $one->file->value, $others->all);

        return new self(...array_filter($this->all, static fn(DefinitionFinding $one): bool => !\in_array($one->file->value, $files, true)));
    }

    public function count(): int
    {
        return \count($this->all);
    }

    /** @return \ArrayIterator<int, DefinitionFinding> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
