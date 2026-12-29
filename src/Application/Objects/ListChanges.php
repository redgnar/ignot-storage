<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ChangeNotReached;
use App\Application\Objects\Port\ChangeReader;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\TypeName;

final readonly class ListChanges
{
    public function __construct(private GetType $getType, private ChangeReader $changes) {}

    /**
     * @throws TypeNotFound
     * @throws ChangeNotReached
     */
    public function __invoke(TypeName $typeName, PageSize $size, ?ChangeNumber $after): ChangePage
    {
        $type = ($this->getType)($typeName);

        if ($after !== null) {
            $newest = $this->changes->newest($type);

            // An empty answer would hide the changes that will get the numbers up to this one.
            if ($newest === null || $newest->value < $after->value) {
                throw ChangeNotReached::of($typeName, $after, $newest);
            }
        }

        $found = $this->changes->list($type, $size, $after);
        $page = $found->first($size);

        return new ChangePage($page, $page->last()->number ?? $after, \count($found) > \count($page));
    }
}
