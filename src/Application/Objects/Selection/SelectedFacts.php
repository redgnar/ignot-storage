<?php

declare(strict_types=1);

namespace App\Application\Objects\Selection;

use App\Domain\Files\FileFacts;

/** What to show of a file. */
final readonly class SelectedFacts
{
    /** @var array<FileFact> */
    private array $facts;

    public function __construct(FileFact ...$facts)
    {
        $this->facts = $facts;
    }

    /** @return array<string, string|int> by their names */
    public function of(FileFacts $facts): array
    {
        $shown = [];

        foreach ($this->facts as $fact) {
            $shown[$fact->value] = $fact->of($facts);
        }

        return $shown;
    }
}
