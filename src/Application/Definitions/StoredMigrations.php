<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/**
 * Those of one type that were switched, the oldest first.
 *
 * @implements \IteratorAggregate<int, StoredMigration>
 */
final readonly class StoredMigrations implements \IteratorAggregate
{
    /** @var list<StoredMigration> */
    private array $all;

    public function __construct(StoredMigration ...$all)
    {
        $this->all = array_values($all);
    }

    /** @return \ArrayIterator<int, StoredMigration> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
