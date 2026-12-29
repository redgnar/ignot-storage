<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ChangeNumber;

final readonly class ChangePage
{
    /**
     * @param ChangeNumber|null $last where the next page begins, null when nothing has changed yet
     * @param bool $more whether that page has something already
     */
    public function __construct(public ObjectChanges $changes, public ?ChangeNumber $last, public bool $more) {}
}
