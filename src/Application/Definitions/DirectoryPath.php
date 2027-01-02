<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\Exception\ValueNotValid;

/** Where the definitions are on this machine. */
final readonly class DirectoryPath
{
    public function __construct(public string $value)
    {
        if ($value === '' || str_contains($value, "\0")) {
            throw new ValueNotValid('The directory needs a name.');
        }
    }
}
