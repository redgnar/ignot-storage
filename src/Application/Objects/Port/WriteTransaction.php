<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Domain\Types\TypeName;

interface WriteTransaction
{
    /**
     * All of the work is kept, or nothing. It is run again when another write got in its way.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @param-immediately-invoked-callable $work
     *
     * @param TypeName|null $type whose objects are written: its definition cannot change until the end, so it is read within the work
     *
     * @return T
     *
     * @throws WriteInterrupted
     * @throws ValueTaken when it would give two objects a value that only one can have
     */
    public function run(callable $work, ?TypeName $type = null): mixed;
}
