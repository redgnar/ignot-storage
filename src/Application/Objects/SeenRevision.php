<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectRevision;
use App\Domain\Types\Field\Fields;

/** A revision as somebody sees it. */
final readonly class SeenRevision
{
    /** @param Fields|null $fields what they see of the version that wrote it, null when that is nothing */
    public function __construct(public ObjectRevision $revision, public ?Fields $fields) {}
}
