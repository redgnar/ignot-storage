<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Port\StoreMarks;
use App\Domain\Objects\StoreMark;

/** Makes whoever follows the changes of any type begin again. */
final readonly class RestartChanges
{
    public function __construct(private StoreMarks $marks) {}

    public function __invoke(): void
    {
        $this->marks->put(StoreMark::random());
    }
}
