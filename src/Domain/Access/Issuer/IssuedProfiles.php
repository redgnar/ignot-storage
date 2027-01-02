<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Access\ProfileName;
use App\Domain\Types\Exception\ValueNotValid;

/**
 * The only profiles an issuer may give.
 *
 * @implements \IteratorAggregate<int, ProfileName>
 */
final readonly class IssuedProfiles implements \IteratorAggregate
{
    public const int MAX = 20;

    /** @var list<ProfileName> */
    private array $names;

    public function __construct(ProfileName ...$names)
    {
        $values = array_map(static fn(ProfileName $name): string => $name->value, $names);

        if ($values === [] || \count($values) > self::MAX || $values !== array_unique($values)) {
            throw new ValueNotValid(\sprintf('An issuer gives 1 to %d profiles, each named once.', self::MAX));
        }

        $this->names = array_values($names);
    }

    /** @return ProfileName|null null when there are several */
    public function only(): ?ProfileName
    {
        return \count($this->names) === 1 ? $this->names[0] : null;
    }

    /** @param mixed $claimed what a token says */
    public function named(mixed $claimed): ?ProfileName
    {
        return array_find($this->names, static fn(ProfileName $name): bool => $name->value === $claimed);
    }

    /** @return \ArrayIterator<int, ProfileName> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->names);
    }
}
