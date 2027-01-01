<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectKey;

/** An object that is not as it was before a deletion, although what was deleted is restored. */
final readonly class LeftObject
{
    /** @param ObjectKey|null $key null when it is not known which objects there are */
    public function __construct(public ?ObjectKey $key, public LeftReason $reason) {}
}
