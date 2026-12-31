<?php

declare(strict_types=1);

namespace App\Application\Types;

final readonly class TablesFinding
{
    /** @param string $place such as "column data_book_v1.title" */
    public function __construct(public TablesProblem $problem, public string $place) {}
}
