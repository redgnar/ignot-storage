<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Application\PageSize;
use App\Application\Types\Port\TypeCatalogue;
use App\Application\Types\SearchWords;
use App\Application\Types\TypeNames;
use App\Application\Types\TypeSummaries;
use App\Application\Types\TypeSummary;
use App\Domain\Types\Description;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;

final readonly class InMemoryCatalogue implements TypeCatalogue
{
    /** @param list<string> $names in order */
    public function __construct(private array $names) {}

    public function search(SearchWords $words, PageSize $size, ?TypeName $after, ?TypeNames $among = null): TypeSummaries
    {
        $found = array_filter($this->names, static function (string $name) use ($words, $after, $among): bool {
            foreach ($words as $word) {
                if (mb_stripos($name . "\nA type.", $word) === false) {
                    return false;
                }
            }

            return ($after === null || $name > $after->value) && ($among === null || $among->has(new TypeName($name)));
        });

        return new TypeSummaries(...array_map(
            static fn(string $name): TypeSummary => new TypeSummary(new TypeName($name), new Description('A type.'), TypeVersion::first()),
            \array_slice($found, 0, $size->value + 1),
        ));
    }
}
