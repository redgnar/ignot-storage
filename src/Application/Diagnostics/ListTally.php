<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

use App\Application\Diagnostics\Shape\ListShape;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeId;

/** What was counted of one shape since the last time it was written down. */
final readonly class ListTally
{
    /**
     * @param MajorVersion $major of the type, because a migration can give the name of a field to another
     * @param int $calls how many lists there were
     * @param int $total in microseconds
     * @param int $longest in microseconds
     * @param float $logarithms the sum of those of the microseconds: divided by the calls it gives a typical time that a few slow ones do not move
     */
    private function __construct(
        public TypeId $type,
        public MajorVersion $major,
        public ListShape $shape,
        public int $calls,
        public int $total,
        public int $longest,
        public float $logarithms,
        public \DateTimeImmutable $first,
        public \DateTimeImmutable $last,
    ) {}

    public static function one(TypeId $type, MajorVersion $major, ListShape $shape, int $microseconds, \DateTimeImmutable $at): self
    {
        $microseconds = max(1, $microseconds);

        return new self($type, $major, $shape, 1, $microseconds, $microseconds, log($microseconds), $at, $at);
    }

    public function and(self $later): self
    {
        return new self(
            $this->type,
            $this->major,
            $this->shape,
            $this->calls + $later->calls,
            $this->total + $later->total,
            max($this->longest, $later->longest),
            $this->logarithms + $later->logarithms,
            $this->first,
            $later->last,
        );
    }

    public function key(): string
    {
        return \sprintf("%s\n%d\n%s", $this->type->value, $this->major->value, $this->shape->key());
    }
}
