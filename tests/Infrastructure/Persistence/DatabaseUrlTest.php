<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DatabaseUrlTest extends KernelTestCase
{
    private mixed $before;

    protected function setUp(): void
    {
        $this->before = $_ENV['DATABASE_URL'] ?? null;
    }

    protected function tearDown(): void
    {
        $_ENV['DATABASE_URL'] = $this->before;
        parent::tearDown();
    }

    public function testAPasswordCanHaveAnyCharacter(): void
    {
        // GIVEN
        $_ENV['DATABASE_URL'] = 'postgresql://app:p%40ss%231%25x%2Fy@nowhere:5432/storage?charset=utf8';

        // WHEN
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        // THEN
        self::assertInstanceOf(Connection::class, $connection);
        self::assertSame('p@ss#1%x/y', $connection->getParams()['password'] ?? null);
    }
}
