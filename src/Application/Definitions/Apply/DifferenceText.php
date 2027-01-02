<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

/** What is different, in the words of the store. */
final readonly class DifferenceText
{
    public function __construct(public string $value) {}
}
