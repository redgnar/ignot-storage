<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ConnectionTest extends KernelTestCase
{
    public function testTheSuiteTalksToTheDatabaseItWasAskedFor(): void
    {
        // GIVEN
        $expected = match (getenv('CONFORMANCE_DATABASE')) {
            'postgresql' => PostgreSQLPlatform::class,
            'mariadb' => MariaDBPlatform::class,
            'sqlite' => SQLitePlatform::class,
            default => self::fail('Run it with make test-conformance DB=…'),
        };
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        // WHEN
        $answer = $connection->fetchOne('SELECT 1');

        // THEN
        self::assertEquals(1, $answer);
        self::assertInstanceOf($expected, $connection->getDatabasePlatform());
    }
}
