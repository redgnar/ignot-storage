<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use Symfony\Component\HttpFoundation\Request;

/** What was typed into the form above a list. Nothing is judged here: the store says what it does not take. */
final readonly class ListParameters
{
    /** @param array<string, string> $values without the empty ones */
    private function __construct(private array $values) {}

    public static function of(Request $request): self
    {
        $values = [];

        foreach ($request->query->all() as $name => $value) {
            if (\is_string($value) && trim($value) !== '') {
                $values[(string) $name] = trim($value);
            }
        }

        return new self($values);
    }

    public function get(string $name, string $otherwise = ''): string
    {
        return $this->values[$name] ?? $otherwise;
    }

    public function without(string ...$names): self
    {
        return new self(array_diff_key($this->values, array_flip($names)));
    }

    /** @return array<string, string> for a link to the same list, from its beginning unless there is a cursor */
    public function with(string $name, string $value): array
    {
        return [$name => $value] + array_diff_key($this->values, ['cursor' => true]);
    }
}
