<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\Field\Fields;

final readonly class ObjectPage
{
    /**
     * @param Fields $shown the fields that were asked for
     * @param string|null $next the cursor of the next page, null on the last one
     */
    public function __construct(public ObjectViews $objects, public Fields $shown, public ?string $next) {}
}
