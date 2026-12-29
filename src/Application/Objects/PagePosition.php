<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Value\FieldValue;

/** The last object of a page. */
final readonly class PagePosition
{
    /** @param FieldValue|null $value of the field the list is sorted by */
    public function __construct(public ?FieldValue $value, public ObjectId $id) {}
}
