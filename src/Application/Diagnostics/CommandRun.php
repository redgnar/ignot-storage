<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

final readonly class CommandRun
{
    public function __construct(public \DateTimeImmutable $at, public bool $hasFailed) {}
}
