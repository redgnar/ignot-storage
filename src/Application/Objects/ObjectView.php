<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\Fields;

final readonly class ObjectView
{
    /** @param Fields $fields those that were read */
    public function __construct(
        public ObjectId $id,
        public RevisionNumber $revision,
        public Authorship $created,
        public Authorship $changed,
        public Fields $fields,
        public ObjectContent $content,
    ) {}
}
