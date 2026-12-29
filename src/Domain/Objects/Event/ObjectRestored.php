<?php

declare(strict_types=1);

namespace App\Domain\Objects\Event;

use App\Domain\Objects\Authorship;
use App\Domain\Types\Field\FieldNames;

final readonly class ObjectRestored implements ObjectWritten
{
    public function __construct(public Authorship $authorship, public FieldNames $fields) {}
}
