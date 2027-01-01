<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Selection\SelectedFields;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRevision;

final readonly class RevisionView
{
    public function __construct(public ObjectId $id, public SelectedFields $shown, public ObjectRevision $revision, public bool $hasMigrated) {}
}
