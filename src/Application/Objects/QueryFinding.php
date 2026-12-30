<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** What is wrong with one parameter of a read. */
final readonly class QueryFinding
{
    public function __construct(public string $parameter, public string $code, public string $message) {}
}
