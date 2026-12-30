<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\Selection\Selection;

final readonly class ReadSelection
{
    public function __construct(private ObjectReader $objects) {}

    /**
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    public function __invoke(ObjectQuery $query, Selection $selection): ShownObjects
    {
        if (!$selection->opensAny()) {
            return self::shown($this->objects->read($query), $selection);
        }

        return $this->objects->snapshot(static function (ObjectSnapshot $snapshot) use ($query, $selection): ShownObjects {
            $shown = self::shown($snapshot->read($query), $selection);
            new OpenedObjects($snapshot)->addTo(...$shown);

            return $shown;
        });
    }

    private static function shown(ObjectViews $views, Selection $selection): ShownObjects
    {
        return new ShownObjects($views->more, ...array_map(static fn(ObjectView $view): ShownObject => new ShownObject($view, $selection), iterator_to_array($views)));
    }
}
