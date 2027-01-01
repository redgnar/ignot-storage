<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** The definition of a type as whoever reads gets it. What is hidden is not in it, and to ask for that is refused. */
final readonly class ShownType
{
    /** @param array<string, bool> $fields whether each can be used in a filter and an order */
    private function __construct(private array $fields, public string $version = '') {}

    /** For a type the profile has no rule for. */
    public static function none(): self
    {
        return new self([]);
    }

    public static function read(mixed $answer): self
    {
        $fields = [];

        foreach (Answer::read($answer)->part('definition')->list('fields') as $field) {
            $fields[$field->text('name')] = $field->isTrue('filterable');
        }

        return new self($fields, Answer::read($answer)->text('version'));
    }

    public function isThere(): bool
    {
        return $this->fields !== [];
    }

    public function has(string $field): bool
    {
        return isset($this->fields[$field]);
    }

    public function comparable(string $field): bool
    {
        return $this->fields[$field] ?? false;
    }

    /** @return string of these parts of a "select" the ones that can be asked for */
    public function select(string ...$parts): string
    {
        return implode(',', array_filter($parts, fn(string $part): bool => $this->has(explode('{', $part)[0])));
    }
}
