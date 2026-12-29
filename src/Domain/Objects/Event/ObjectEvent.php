<?php

declare(strict_types=1);

namespace App\Domain\Objects\Event;

use App\Domain\Objects\Authorship;
use App\Domain\Types\Field\FieldNames;

/** What happened to an object, in the past tense. */
interface ObjectEvent
{
    public Authorship $authorship { get; }

    /** Those whose value is another one than before. */
    public FieldNames $fields { get; }
}
