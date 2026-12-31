<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Domain\Objects\ObjectId;

/** How far a dry run came. */
final readonly class Portion
{
    /** @param ObjectId|null $last null when there was none */
    public function __construct(public ?ObjectId $last, public bool $more) {}
}
