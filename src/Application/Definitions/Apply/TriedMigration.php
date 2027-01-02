<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\ProfileNames;
use App\Application\Migrations\FindingCounts;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;

/** What a dry run said. */
final readonly class TriedMigration
{
    /**
     * @param bool $more whether there are objects nobody looked at
     * @param FindingCounts $findings why objects do not pass
     * @param FindingCounts $emptied which fields would lose a value
     * @param ProfileNames $closed those that would open nothing of the type any more
     */
    public function __construct(
        public TypeName $type,
        public int $lookedAt,
        public bool $more,
        public FindingCounts $findings,
        public FindingCounts $emptied,
        public ProfileNames $closed,
    ) {}

    public function passes(): bool
    {
        return \count($this->findings) === 0 && \count($this->emptied) === 0 && \count($this->closed) === 0;
    }

    /** @param ProfileNames $others those that are saved afterwards */
    public function closingOnly(ProfileNames $others): self
    {
        $names = array_map(static fn(ProfileName $name): string => $name->value, iterator_to_array($others));
        $closed = array_filter(iterator_to_array($this->closed), static fn(ProfileName $name): bool => !\in_array($name->value, $names, true));

        return new self($this->type, $this->lookedAt, $this->more, $this->findings, $this->emptied, new ProfileNames(...$closed));
    }
}
