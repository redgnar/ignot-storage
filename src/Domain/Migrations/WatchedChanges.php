<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\TypeName;

/**
 * How far the changes of other types were when somebody last looked whether their objects are still there.
 *
 * @implements \IteratorAggregate<string, ChangeNumber|null>
 */
final readonly class WatchedChanges implements \IteratorAggregate
{
    /** @param array<string, ChangeNumber|null> $newest by the names of the types, null when none of their objects had changed */
    private function __construct(private array $newest) {}

    public static function none(): self
    {
        return new self([]);
    }

    public function with(TypeName $type, ?ChangeNumber $newest): self
    {
        return new self([$type->value => $newest] + $this->newest);
    }

    /** @return \ArrayIterator<string, ChangeNumber|null> by the name of the type */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->newest);
    }
}
