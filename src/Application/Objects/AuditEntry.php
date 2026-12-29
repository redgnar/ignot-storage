<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\FieldNames;

final readonly class AuditEntry
{
    /**
     * @param RevisionNumber $revision the one the change made
     * @param FieldNames $fields those that got another value
     */
    public function __construct(
        public ChangeNumber $change,
        public AuditedOperation $operation,
        public RevisionNumber $revision,
        public Authorship $authorship,
        public FieldNames $fields,
    ) {}
}
