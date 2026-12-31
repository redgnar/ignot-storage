<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Application\Types\Port\TypeCatalogue;
use App\Application\Types\SearchWords;
use App\Domain\Types\Type;

/** @implements \IteratorAggregate<int, Type> */
final readonly class TypesWithFiles implements \IteratorAggregate
{
    public function __construct(private TypeCatalogue $types, private GetType $getType) {}

    /** @return \Generator<int, Type> */
    public function getIterator(): \Generator
    {
        $size = new PageSize(PageSize::MAX);
        $after = null;

        do {
            $found = $this->types->search(SearchWords::in(''), $size, $after);

            foreach ($found->first($size) as $summary) {
                $after = $summary->name;
                $type = ($this->getType)($summary->name);

                if ($type->definition->fields->haveFiles()) {
                    yield $type;
                }
            }
        } while (\count($found) > $size->value);
    }
}
