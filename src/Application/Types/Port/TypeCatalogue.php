<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Application\PageSize;
use App\Application\Types\SearchWords;
use App\Application\Types\TypeNames;
use App\Application\Types\TypeSummaries;
use App\Domain\Types\TypeName;

interface TypeCatalogue
{
    /**
     * Active types whose name or description contains every word, whatever its case, by name.
     * One more than fits on the page, when there is one: it says that another page follows.
     *
     * @param TypeNames|null $among null for all of them
     */
    public function search(SearchWords $words, PageSize $size, ?TypeName $after, ?TypeNames $among = null): TypeSummaries;
}
