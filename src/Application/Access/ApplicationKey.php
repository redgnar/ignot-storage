<?php

declare(strict_types=1);

namespace App\Application\Access;

/** What an application shows to be let in, as it was sent. */
final readonly class ApplicationKey
{
    public function __construct(#[\SensitiveParameter] public string $value) {}
}
