<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\TypeName;
use Ingot\Tree\JsonNode;

/** What somebody wants to become of one object. */
final readonly class ObjectWrite
{
    private function __construct(
        public TypeName $type,
        public ObjectId $id,
        public ?JsonNode $content,
        public ?ExpectedRevision $expected,
    ) {}

    public static function put(TypeName $type, ObjectId $id, JsonNode $content, ?ExpectedRevision $expected = null): self
    {
        return new self($type, $id, $content, $expected);
    }

    public static function delete(TypeName $type, ObjectId $id, ?ExpectedRevision $expected = null): self
    {
        return new self($type, $id, null, $expected);
    }
}
