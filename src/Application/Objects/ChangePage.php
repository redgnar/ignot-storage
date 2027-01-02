<?php

declare(strict_types=1);

namespace App\Application\Objects;

final readonly class ChangePage
{
    /**
     * @param ChangePosition|null $last where the next page begins, null when nothing has changed yet
     * @param bool $more whether that page has something already
     */
    public function __construct(public ObjectChanges $changes, public ?ChangePosition $last, public bool $more) {}
}
