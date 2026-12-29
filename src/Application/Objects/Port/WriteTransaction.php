<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\Exception\WriteInterrupted;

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
     * @return T
     *
     * @throws WriteInterrupted
     */
    public function run(callable $work): mixed;
}
