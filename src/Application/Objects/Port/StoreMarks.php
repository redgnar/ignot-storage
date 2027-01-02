<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Domain\Objects\StoreMark;

interface StoreMarks
{
    /**
     * The mark of now, null for a store that was never brought back.
     *
     * @phpstan-impure
     */
    public function current(): ?StoreMark;

    /** In the place of the one before. */
    public function put(StoreMark $mark): void;
}
