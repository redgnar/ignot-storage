<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Access\Port\ProfileCatalogue;
use App\Application\PageSize;
use App\Application\Types\Port\TypeCatalogue;
use App\Application\Types\SearchWords;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;

final readonly class DefinedNames
{
    public function __construct(private TypeCatalogue $types, private ProfileCatalogue $profiles) {}

    /** @return \Generator<int, TypeName> in their order */
    public function types(?TypeName $after = null): \Generator
    {
        $size = new PageSize(PageSize::MAX);

        do {
            $found = $this->types->search(SearchWords::in(''), $size, $after, null);

            foreach ($found->first($size) as $summary) {
                yield $after = $summary->name;
            }
        } while (\count($found) > $size->value);
    }

    /** @return \Generator<int, ProfileName> in their order */
    public function profiles(?ProfileName $after = null): \Generator
    {
        $size = new PageSize(PageSize::MAX);

        do {
            $found = $this->profiles->list($size, $after);

            foreach ($found->first($size) as $summary) {
                yield $after = $summary->name;
            }
        } while (\count($found) > $size->value);
    }
}
