<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Application\Types\Port\DefinitionLock;

final class FreeLock implements DefinitionLock
{
    public function hold(callable $work): void
    {
        $work();
    }

    public function holdForLong(callable $work): void
    {
        $work();
    }
}
