<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\RequestMeasures;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectSnapshot;

/** Lists that were refused are not measured, but those that took too long are. */
final readonly class MeasuredObjectReader implements ObjectReader
{
    public function __construct(private ObjectReader $objects, private RequestMeasures $measures) {}

    public function read(ObjectQuery $query): ObjectViews
    {
        return $query->ids !== null ? $this->objects->read($query) : $this->snapshot(static fn(ObjectSnapshot $snapshot): ObjectViews => $snapshot->read($query));
    }

    public function snapshot(\Closure $work): mixed
    {
        $measured = null;

        try {
            $result = $this->objects->snapshot(static function (ObjectSnapshot $snapshot) use ($work, &$measured): mixed {
                return $work($measured = new MeasuredObjectSnapshot($snapshot));
            });
        } catch (ReadInterrupted $exception) {
            $this->keep($measured);

            throw $exception;
        }

        $this->keep($measured);

        return $result;
    }

    private function keep(?MeasuredObjectSnapshot $snapshot): void
    {
        $list = $snapshot?->list();

        if ($list !== null) {
            $this->measures->list($list);
        }
    }
}
