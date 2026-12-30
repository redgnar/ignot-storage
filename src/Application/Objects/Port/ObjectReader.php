<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;

interface ObjectReader
{
    /**
     * Every object as it was at one moment, with its structures and lists.
     *
     * @throws QueryNotValid when the lists of a page are too long to be read at once
     * @throws ReadInterrupted when a page takes too long
     */
    public function read(ObjectQuery $query): ObjectViews;

    /**
     * @template T
     *
     * @param \Closure(ObjectSnapshot): T $work
     *
     * @return T
     *
     * @throws QueryNotValid when there is too much to be read at once
     * @throws ReadInterrupted when all of it takes too long
     */
    public function snapshot(\Closure $work): mixed;
}
