<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\UnexpectedVersion;
use App\Domain\Types\Exception\ValueNotValid;

/** The version of a type that whoever changes it has seen. */
final readonly class ExpectedVersion
{
    private function __construct(public TypeVersion $value) {}

    /** @throws ValueNotValid */
    public static function parse(string $text): self
    {
        return new self(TypeVersion::parse($text));
    }

    /** @throws UnexpectedVersion */
    public function check(TypeVersion $actual): void
    {
        if (!$this->value->equals($actual)) {
            throw UnexpectedVersion::of($this->value, $actual);
        }
    }
}
