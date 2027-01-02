<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Metrics;

use App\Application\Metrics\MeasuredRequest;
use App\Application\Metrics\MeasuredWrite;
use App\Application\Metrics\RequestMeasures;
use App\Application\Metrics\RouteName;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Types\TypeName;
use App\Infrastructure\Metrics\MeasuredWriteTransaction;
use PHPUnit\Framework\TestCase;

final class MeasuredWriteTransactionTest extends TestCase
{
    public function testAWriteThatIsRunAgainCountsItsObjectsOnce(): void
    {
        // WHEN
        $measured = self::measured(3, false);

        // THEN
        self::assertSame(2, $measured->objects);
        self::assertEquals(new MeasuredWrite(0.0, 2, 0), $measured->write);
    }

    public function testAnAbandonedWriteChangedNothing(): void
    {
        // WHEN
        $measured = self::measured(3, true);

        // THEN
        self::assertNull($measured->objects);
        self::assertEquals(new MeasuredWrite(0.0, 2, 1), $measured->write);
    }

    public function testAWriteThatNeverBeganWasNotRepeated(): void
    {
        // WHEN
        $measured = self::measured(0, true);

        // THEN
        self::assertEquals(new MeasuredWrite(0.0, 0, 1), $measured->write);
    }

    public function testWhatWritesNoObjectsIsNoWrite(): void
    {
        // WHEN
        $measured = self::measured(1, false, null);

        // THEN
        self::assertNull($measured->write);
    }

    private static function measured(int $attempts, bool $isAbandoned, ?TypeName $type = new TypeName('contract')): MeasuredRequest
    {
        $measures = new RequestMeasures();
        $measures->begin();
        $transaction = new MeasuredWriteTransaction(new class ($attempts, $isAbandoned) implements WriteTransaction {
            public function __construct(private int $attempts, private bool $isAbandoned) {}

            public function run(callable $work, TypeName ...$types): mixed
            {
                for ($attempt = 1; $attempt < $this->attempts; ++$attempt) {
                    $work();
                }

                if ($this->isAbandoned && $this->attempts > 0) {
                    $work();
                }

                return $this->isAbandoned ? throw new WriteInterrupted(new \RuntimeException()) : $work();
            }
        }, $measures);

        try {
            $transaction->run(static fn() => $measures->objects(2), ...($type === null ? [] : [$type]));
        } catch (WriteInterrupted) {
            self::assertTrue($isAbandoned);
        }

        return $measures->finish(RouteName::none(), $type, 200);
    }
}
