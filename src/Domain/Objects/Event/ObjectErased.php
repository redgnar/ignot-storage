<?php

declare(strict_types=1);

namespace App\Domain\Objects\Event;

use App\Domain\Objects\Authorship;
use App\Domain\Types\Field\FieldNames;

/** Deleted for good, with the content of every revision. */
final readonly class ObjectErased implements ObjectEvent
{
    public function __construct(public Authorship $authorship, public FieldNames $fields) {}
}
