<?php

declare(strict_types=1);

namespace App\Domain\Objects\Document;

/** One write, under the name of what it does. */
final readonly class WriteDocument
{
    public function __construct(public ?NamedObjectDocument $put = null, public ?NamedObjectDocument $delete = null) {}
}
