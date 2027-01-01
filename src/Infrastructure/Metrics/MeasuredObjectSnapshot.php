<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Access\VisibleType;
use App\Application\Metrics\MeasuredList;
use App\Application\Objects\DependentIds;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Domain\Files\FileIds;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;

final class MeasuredObjectSnapshot implements ObjectSnapshot
{
    private ?MeasuredList $list = null;

    public function __construct(private readonly ObjectSnapshot $snapshot) {}

    /** @return MeasuredList|null null when it read objects by their ids only */
    public function list(): ?MeasuredList
    {
        return $this->list;
    }

    public function read(ObjectQuery $query): ObjectViews
    {
        if ($query->ids !== null) {
            return $this->snapshot->read($query);
        }

        $since = hrtime(true);

        try {
            return $this->snapshot->read($query);
        } finally {
            $this->list = new MeasuredList($query, (hrtime(true) - $since) / 1_000_000_000);
        }
    }

    public function ids(ObjectQuery $query): ObjectIds
    {
        return $this->snapshot->ids($query);
    }

    public function firstDependents(VisibleType $type, ObjectIds $owners, int $each): DependentIds
    {
        return $this->snapshot->firstDependents($type, $owners, $each);
    }

    public function files(Type $type, FileIds $ids): StoredFiles
    {
        return $this->snapshot->files($type, $ids);
    }
}
