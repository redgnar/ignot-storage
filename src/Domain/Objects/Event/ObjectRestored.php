<?php

declare(strict_types=1);

namespace App\Domain\Objects\Event;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\FieldNames;

final readonly class ObjectRestored implements ObjectEvent
{
    /** @param bool $wasDeleted whether the object came back */
    public function __construct(public Authorship $authorship, public FieldNames $fields, public RevisionNumber $from, public bool $wasDeleted = false) {}
}
