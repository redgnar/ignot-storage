<?php

declare(strict_types=1);

namespace App\Domain\Access;

/** What is seen of a value. */
enum Visibility: string
{
    case Show = 'show';
    case Mask = 'mask';
    case Hide = 'hide';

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
