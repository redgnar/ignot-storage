<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Value\SimpleValue;

/** The last object of a page. */
final readonly class PagePosition
{
    /** @param SimpleValue|null $value of the field the list is sorted by */
    public function __construct(public ?SimpleValue $value, public ObjectId $id) {}
}
