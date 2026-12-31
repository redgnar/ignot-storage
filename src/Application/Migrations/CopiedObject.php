<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;

/** An object with its new content. Everything else about it stays. */
final readonly class CopiedObject
{
    public function __construct(public ObjectId $id, public RevisionNumber $revision, public Authorship $changed, public ObjectContent $content) {}
}
