<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Types\Port\TypeCatalogue;

final readonly class SearchTypes
{
    public function __construct(private TypeCatalogue $catalogue) {}

    public function __invoke(string $text, int $limit, ?string $cursor): TypePage
    {
        $words = preg_split('/\s+/u', $text, flags: \PREG_SPLIT_NO_EMPTY);

        if ($words === false) {
            throw new \InvalidArgumentException('The text to search for is not valid UTF-8.');
        }

        $found = $this->catalogue->search($words, $limit + 1, $cursor);
        $page = \array_slice($found, 0, $limit);

        return new TypePage($page, \count($found) > $limit ? array_last($page)?->name : null);
    }
}
