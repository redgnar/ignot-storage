<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class TypeVersion
{
    public function __construct(public MajorVersion $major, public MinorVersion $minor) {}

    public static function first(): self
    {
        return new self(new MajorVersion(1), new MinorVersion(0));
    }

    /** @throws ValueNotValid */
    public static function parse(string $text): self
    {
        return preg_match('/^([1-9]\d{0,8})\.(0|[1-9]\d{0,8})$/D', $text, $parts) === 1
            ? new self(new MajorVersion((int) $parts[1]), new MinorVersion((int) $parts[2]))
            : throw new ValueNotValid('A version is written like 2.1.');
    }

    public function nextMinor(): self
    {
        return new self($this->major, new MinorVersion($this->minor->value + 1));
    }

    public function nextMajor(): self
    {
        return new self(new MajorVersion($this->major->value + 1), new MinorVersion(0));
    }

    public function equals(self $other): bool
    {
        return $this->toString() === $other->toString();
    }

    public function toString(): string
    {
        return $this->major->value . '.' . $this->minor->value;
    }
}
