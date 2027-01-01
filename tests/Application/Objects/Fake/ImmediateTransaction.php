<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Fake;

use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Types\TypeName;

final class ImmediateTransaction implements WriteTransaction
{
    public function run(callable $work, ?TypeName $type = null): mixed
    {
        return $work();
    }
}
