<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRevision;
use App\Domain\Types\Field\Fields;

final readonly class RevisionView
{
    public function __construct(public ObjectId $id, public Fields $fields, public ObjectRevision $revision) {}
}
