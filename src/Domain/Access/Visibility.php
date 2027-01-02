<?php

declare(strict_types=1);

namespace App\Domain\Access;

/** What is seen of a value, and whether it can be changed. */
enum Visibility: string
{
    case Write = 'write';

    case Show = 'show';
    case Mask = 'mask';
    case Hide = 'hide';

    /** Whether the value itself is seen. */
    public function showsAll(): bool
    {
        return $this === self::Write || $this === self::Show;
    }

    public function orStricter(self $other): self
    {
        return $this->showsMoreThan($other) ? $other : $this;
    }

    public function showsMoreThan(self $other): bool
    {
        $order = self::cases();

        return array_search($this, $order, true) < array_search($other, $order, true);
    }
}
