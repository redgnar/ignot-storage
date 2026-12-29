<?php

declare(strict_types=1);

namespace App\Application\Types;

/** @implements \IteratorAggregate<int, non-empty-string> */
final readonly class SearchWords implements \IteratorAggregate
{
    /** @param list<non-empty-string> $words */
    private function __construct(private array $words) {}

    public static function in(string $text): self
    {
        $words = preg_split('/\s+/u', $text, flags: \PREG_SPLIT_NO_EMPTY);

        return $words === false ? throw new \InvalidArgumentException('The text to search for is not valid UTF-8.') : new self($words);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->words);
    }
}
