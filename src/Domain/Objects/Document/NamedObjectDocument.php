<?php

declare(strict_types=1);

namespace App\Domain\Objects\Document;

use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Name as Key;

/** Which object is put or deleted. A content is taken out before, because only its type can judge it. */
final readonly class NamedObjectDocument
{
    public function __construct(
        public TypeName $type,
        public ObjectId $id,
        #[Key('expected_revision')]
        #[Constraints(minimum: 0, maximum: RevisionNumber::MAX)]
        public ?int $expectedRevision = null,
    ) {}
}
