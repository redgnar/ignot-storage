<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

/** What a formula made, before the field reads it. */
final readonly class ComputedValue
{
    public function __construct(public string|int|float|bool $value) {}
}
