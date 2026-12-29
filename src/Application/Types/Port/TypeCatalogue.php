<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Application\Types\TypeSummary;

interface TypeCatalogue
{
    /**
     * Active types whose name or description contains every word, whatever its case, by name.
     *
     * @param list<string> $words
     *
     * @return list<TypeSummary>
     */
    public function search(array $words, int $limit, ?string $after): array;
}
