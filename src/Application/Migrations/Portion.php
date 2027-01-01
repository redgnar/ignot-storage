<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Domain\Objects\ObjectId;

/** How far a dry run came. */
final readonly class Portion
{
    /** Of objects that are read together. One has up to 4 MB, and is in the memory several times until it is written. */
    public const int MAX_CHARACTERS = 4_000_000;

    /** @param ObjectId|null $last null when there was none */
    public function __construct(public ?ObjectId $last, public bool $more) {}
}
