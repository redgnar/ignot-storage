<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeName;

/**
 * The major version of each type whose fields the rules of a profile were written for.
 *
 * @implements \IteratorAggregate<string, MajorVersion>
 */
final readonly class CheckedVersions implements \IteratorAggregate
{
    /** @param array<string, MajorVersion> $versions by the names of the types */
    public function __construct(private array $versions = []) {}

    /** The first one when nobody knows, so that no field that came later is taken for one the rule names. */
    public function of(TypeName $type): MajorVersion
    {
        return $this->versions[$type->value] ?? new MajorVersion(1);
    }

    /** @return \ArrayIterator<string, MajorVersion> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->versions);
    }
}
