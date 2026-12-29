<?php

declare(strict_types=1);

namespace App\Domain\Objects\Event;

use App\Domain\Objects\Authorship;

final readonly class ObjectChanged implements ObjectEvent
{
    public function __construct(public Authorship $authorship) {}
}
