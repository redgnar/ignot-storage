<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

final readonly class SelectQuery
{
    public function __construct(public string $select = '') {}
}
