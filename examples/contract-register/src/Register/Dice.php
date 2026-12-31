<?php

declare(strict_types=1);

namespace ContractRegister\Register;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/** Draws the same values for the same name every time. */
final readonly class Dice
{
    private const string TODAY = '2026-12-01';

    private Randomizer $randomizer;

    public function __construct(string $name)
    {
        $this->randomizer = new Randomizer(new Xoshiro256StarStar(hash('sha256', $name, true)));
    }

    public function between(int $lowest, int $highest): int
    {
        return $this->randomizer->getInt($lowest, $highest);
    }

    public function chance(int $percent): bool
    {
        return $this->between(1, 100) <= $percent;
    }

    /**
     * @template T
     *
     * @param non-empty-list<T> $of
     *
     * @return T
     */
    public function pick(array $of): mixed
    {
        return $of[$this->between(0, \count($of) - 1)];
    }

    /**
     * @param non-empty-list<string> $of
     *
     * @return list<string>
     */
    public function some(array $of): array
    {
        return array_values(array_filter($of, fn(): bool => $this->chance(30)));
    }

    public function digits(int $count): string
    {
        return $this->randomizer->getBytesFromString('0123456789', max(1, $count));
    }

    /** A day at least so many days ago, and not before the first one. */
    public function dayFrom(\DateTimeImmutable $first, int $fewest): \DateTimeImmutable
    {
        return $this->daysAgo($fewest, $first->diff(new \DateTimeImmutable(self::TODAY, new \DateTimeZone('UTC')))->days);
    }

    public function daysAgo(int $fewest, int $most): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::TODAY, new \DateTimeZone('UTC'))->modify(\sprintf('-%d days', $this->between($fewest, $most)));
    }
}
