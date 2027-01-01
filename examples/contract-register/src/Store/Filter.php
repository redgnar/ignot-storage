<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** Conditions an object meets all together. */
final readonly class Filter
{
    /** The highest character there is, so everything that begins with a text comes before the text and this one. */
    private const string LAST_CHARACTER = "\u{10FFFF}";

    /** @var list<string> */
    private array $conditions;

    public function __construct(string ...$conditions)
    {
        $this->conditions = array_values($conditions);
    }

    /** An empty value is no condition. */
    public function equal(string $field, string $value): self
    {
        return $value === '' ? $this : $this->with($field . ' == ' . self::quoted($value));
    }

    public function atMost(string $field, string $value): self
    {
        return $value === '' ? $this : $this->with($field . ' <= ' . self::quoted($value));
    }

    /** In the same case of letters, because the store compares the codes of characters. */
    public function beginsWith(string $field, string $value): self
    {
        return $value === '' ? $this : $this->with(\sprintf('%s >= %s and %1$s < %s', $field, self::quoted($value), self::quoted($value . self::LAST_CHARACTER)));
    }

    /** Whatever the case and the accents of both. */
    public function contains(string $field, string $value): self
    {
        return $value === '' ? $this : $this->with($field . ' contains ' . self::quoted($value));
    }

    /** @param non-empty-list<string> $values */
    public function in(string $field, array $values): self
    {
        return $this->with(\sprintf('%s in [%s]', $field, implode(', ', array_map(self::quoted(...), $values))));
    }

    public function toString(): string
    {
        return implode(' and ', $this->conditions);
    }

    private function with(string $condition): self
    {
        return new self(...$this->conditions, ...[$condition]);
    }

    private static function quoted(string $value): string
    {
        return "'" . addcslashes($value, "'\\") . "'";
    }
}
