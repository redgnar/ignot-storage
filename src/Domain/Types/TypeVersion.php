<?php

declare(strict_types=1);

namespace App\Domain\Types;

final readonly class TypeVersion
{
    public function __construct(public MajorVersion $major, public MinorVersion $minor) {}

    public static function first(): self
    {
        return new self(new MajorVersion(1), new MinorVersion(0));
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
