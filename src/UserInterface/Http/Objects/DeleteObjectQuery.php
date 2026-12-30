<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

final readonly class DeleteObjectQuery
{
    public function __construct(public bool $erase = false) {}
}
