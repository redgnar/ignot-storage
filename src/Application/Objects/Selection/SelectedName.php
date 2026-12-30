<?php

declare(strict_types=1);

namespace App\Application\Objects\Selection;

/** A name in a selection as it was written. */
final readonly class SelectedName
{
    /** @param list<self>|null $inside null without braces */
    public function __construct(public string $name, public ?array $inside) {}
}
