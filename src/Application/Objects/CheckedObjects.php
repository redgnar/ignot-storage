<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Files\FileClaims;

/** What their contents name: it stays as it is until the transaction ends. */
final readonly class CheckedObjects
{
    public function __construct(public ObjectFindings $findings, public FileClaims $files) {}
}
