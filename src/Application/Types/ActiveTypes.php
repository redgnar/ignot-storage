<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\PageSize;
use App\Application\Types\Port\TypeCatalogue;
use App\Domain\Types\Type;

/** @implements \IteratorAggregate<int, Type> */
final readonly class ActiveTypes implements \IteratorAggregate
{
    public function __construct(private TypeCatalogue $types, private GetType $getType) {}

    /** @return \Generator<int, Type> by name */
    public function getIterator(): \Generator
    {
        $size = new PageSize(PageSize::MAX);
        $after = null;

        do {
            $found = $this->types->search(SearchWords::in(''), $size, $after, null);

            foreach ($found->first($size) as $summary) {
                $after = $summary->name;

                yield ($this->getType)($summary->name);
            }
        } while (\count($found) > $size->value);
    }
}
