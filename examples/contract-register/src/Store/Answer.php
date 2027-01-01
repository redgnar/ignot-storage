<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** One JSON object of an answer. A member that is not what the store promises is an error at once. */
final readonly class Answer
{
    /** @param array<string, mixed> $members */
    private function __construct(private array $members) {}

    public static function read(mixed $json): self
    {
        if (!\is_array($json)) {
            throw new \UnexpectedValueException('The store answered with something that is no object.');
        }

        /** @var array<string, mixed> $json */
        return new self($json);
    }

    public function text(string $name): string
    {
        $value = $this->members[$name] ?? null;

        return \is_string($value) ? $value : throw self::unexpected($name);
    }

    public function textOrNull(string $name): ?string
    {
        return ($this->members[$name] ?? null) === null ? null : $this->text($name);
    }

    public function number(string $name): int
    {
        return $this->numberOrNull($name) ?? throw self::unexpected($name);
    }

    public function numberOrNull(string $name): ?int
    {
        $value = $this->members[$name] ?? null;

        return $value === null || \is_int($value) ? $value : throw self::unexpected($name);
    }

    public function isTrue(string $name): bool
    {
        return ($this->members[$name] ?? null) === true;
    }

    public function part(string $name): self
    {
        return self::read($this->members[$name] ?? null);
    }

    public function change(string $name): Change
    {
        $change = $this->part($name);

        return new Change(new \DateTimeImmutable($change->text('at')), $change->text('by'));
    }

    /** @return array<string, mixed>|null with a Mask in the place of each value that is masked */
    public function content(): ?array
    {
        $masked = \array_key_exists('masked', $this->members) ? $this->texts('masked') : [];

        return ($this->members['content'] ?? null) === null ? null : self::read(Mask::in(self::read($this->members['content'])->members, $masked))->members;
    }

    /** @return list<self> */
    public function list(string $name): array
    {
        $value = $this->members[$name] ?? null;

        return \is_array($value) ? array_map(self::read(...), array_values($value)) : throw self::unexpected($name);
    }

    /** @return list<string> */
    public function texts(string $name): array
    {
        $value = $this->members[$name] ?? null;

        return \is_array($value) ? array_values(array_filter($value, \is_string(...))) : throw self::unexpected($name);
    }

    private static function unexpected(string $name): \UnexpectedValueException
    {
        return new \UnexpectedValueException(\sprintf('The store answered with something unexpected as "%s".', $name));
    }
}
