<?php

declare(strict_types=1);

namespace Brokerage\Store;

final readonly class NewObject
{
    /** @param array<string, mixed> $content */
    public function __construct(
        public ObjectType $type,
        public ObjectId $id,
        public array $content,
    ) {}
}
