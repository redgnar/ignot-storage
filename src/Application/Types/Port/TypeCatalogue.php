<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Application\Types\SearchWords;
use App\Application\Types\TypeSummaries;
use App\Domain\Types\TypeName;

interface TypeCatalogue
{
    /** Active types whose name or description contains every word, whatever its case, by name. */
    public function search(SearchWords $words, int $limit, ?TypeName $after): TypeSummaries;
}
