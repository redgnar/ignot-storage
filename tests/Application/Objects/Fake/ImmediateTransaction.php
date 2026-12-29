<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Fake;

use App\Application\Objects\Port\WriteTransaction;

final class ImmediateTransaction implements WriteTransaction
{
    public function run(callable $work): mixed
    {
        return $work();
    }
}
