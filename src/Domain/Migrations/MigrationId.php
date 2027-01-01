<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class MigrationId
{
    public function __construct(public string $value)
    {
        if (preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $value) !== 1) {
            throw new ValueNotValid(\sprintf('"%s" is not a UUID in lowercase.', $value));
        }
    }
}
