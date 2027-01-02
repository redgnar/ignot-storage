<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Metrics;

use App\Application\Diagnostics\Shape\ListShape;
use App\Application\Metrics\MeasuredRequest;
use Psr\Log\LoggerInterface;

final readonly class SlowRequestLog
{
    /** @param float $limit in seconds */
    public function __construct(private LoggerInterface $logger, private float $limit) {}

    public function tell(MeasuredRequest $request): void
    {
        if ($request->seconds <= $this->limit) {
            return;
        }

        $this->logger->warning(\sprintf(
            'Slow: %s%s %d took %.2f s, %.2f s of it in %d queries.%s',
            $request->route->value === '' ? 'no route' : $request->route->value,
            $request->type === null ? '' : ' ' . $request->type->value,
            $request->status,
            $request->seconds,
            $request->secondsInDatabase,
            $request->queries,
            $request->list === null ? '' : \sprintf(' The list: %s, %.2f s.', ListShape::of($request->list->query)->toString(), $request->list->seconds),
        ));
    }
}
