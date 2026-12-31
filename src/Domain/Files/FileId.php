<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;

/** A UUID of version 7, in either case and kept in lowercase. */
final readonly class FileId
{
    public string $value;

    public function __construct(string $value)
    {
        if (preg_match('/' . ObjectId::PATTERN . '/D', $value) !== 1) {
            throw new ValueNotValid('The id of a file is a UUID of version 7.');
        }

        $this->value = strtolower($value);
    }
}
