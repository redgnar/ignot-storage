<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Application\Types\Port\TypeCatalogue;
use App\Application\Types\TypeSummary;
use App\Domain\Types\Version;

final class InMemoryCatalogue implements TypeCatalogue
{
    /** @var list<string> */
    public array $words = [];

    /** @param list<string> $names in order */
    public function __construct(private readonly array $names) {}

    public function search(array $words, int $limit, ?string $after): array
    {
        $this->words = $words;
        $rest = array_filter($this->names, static fn(string $name): bool => $after === null || $name > $after);

        return array_map(static fn(string $name): TypeSummary => new TypeSummary($name, '', Version::first()), \array_slice($rest, 0, $limit));
    }
}
