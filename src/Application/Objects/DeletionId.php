<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** Of one object that somebody deleted, with everything that went or changed because of it. */
final readonly class DeletionId
{
    public function __construct(public string $value) {}
}
