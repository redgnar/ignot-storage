<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Types\Port\TypeCatalogue;
use App\Domain\Types\TypeName;

final readonly class SearchTypes
{
    public function __construct(private TypeCatalogue $catalogue) {}

    public function __invoke(SearchWords $words, int $limit, ?TypeName $cursor): TypePage
    {
        $found = $this->catalogue->search($words, $limit + 1, $cursor);
        $page = $found->first($limit);

        return new TypePage($page, \count($found) > $limit ? $page->last()?->name : null);
    }
}
