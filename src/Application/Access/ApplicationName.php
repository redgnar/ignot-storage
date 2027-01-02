<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Types\Exception\ValueNotValid;

/** What an application with a key of its own is called in the settings. */
final readonly class ApplicationName
{
    private const string PATTERN = '/^[A-Za-z0-9_-]+$/D';

    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new ValueNotValid('The name of an application has letters, digits, "_" and "-".');
        }
    }
}
