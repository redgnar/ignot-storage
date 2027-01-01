<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\RequestMeasures;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Types\TypeName;

final readonly class MeasuredWriteTransaction implements WriteTransaction
{
    public function __construct(private WriteTransaction $transaction, private RequestMeasures $measures) {}

    public function run(callable $work, ?TypeName $type = null): mixed
    {
        if ($type === null) {
            return $this->transaction->run($work);
        }

        $attempts = 0;
        $isAbandoned = $isKept = false;

        try {
            $result = $this->transaction->run(function () use ($work, &$attempts): mixed {
                ++$attempts;
                $this->measures->forgetObjects();

                return $work();
            }, $type);
            $isKept = true;

            return $result;
        } catch (WriteInterrupted $exception) {
            $isAbandoned = true;

            throw $exception;
        } finally {
            if (!$isKept) {
                $this->measures->forgetObjects();
            }

            $this->measures->write(max(0, $attempts - 1), $isAbandoned);
        }
    }
}
