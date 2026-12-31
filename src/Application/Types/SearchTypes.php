<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Reader;
use App\Application\PageSize;
use App\Application\Types\Port\TypeCatalogue;
use App\Domain\Types\TypeName;

final readonly class SearchTypes
{
    public function __construct(private TypeCatalogue $catalogue) {}

    /** @throws TokenForOneFile */
    public function __invoke(Reader $reader, SearchWords $words, PageSize $size, ?TypeName $cursor): TypePage
    {
        $found = $this->catalogue->search($words, $size, $cursor, $reader->types());
        $page = $found->first($size);

        return new TypePage($page, \count($found) > $size->value ? $page->last()?->name : null);
    }
}
