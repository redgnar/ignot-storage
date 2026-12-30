<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

final class DeadlockTest extends ConformanceTestCase
{
    public function testAWriteIsTriedAgain(): void
    {
        // GIVEN
        $attempts = 0;

        // WHEN
        new DbalWriteTransaction($this->connection)->run(static function () use (&$attempts): void {
            if (++$attempts < 3) {
                throw self::deadlock();
            }
        });

        // THEN
        self::assertSame(3, $attempts);
    }

    public function testAWriteThatKeepsMeetingAnotherIsInterrupted(): void
    {
        // THEN
        $this->expectException(WriteInterrupted::class);

        // WHEN
        new DbalWriteTransaction($this->connection)->run(static fn(): never => throw self::deadlock());
    }

    public function testADefinitionThatMetAWriteCanBeSentAgain(): void
    {
        // THEN
        $this->expectException($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? DefinitionLockTaken::class : DeadlockException::class);

        // WHEN
        new DbalDefinitionLock($this->connection)->hold(static fn(): never => throw self::deadlock());
    }

    private static function deadlock(): DeadlockException
    {
        return new DeadlockException(new class ('A deadlock.', '40001') extends AbstractException {}, null);
    }
}
