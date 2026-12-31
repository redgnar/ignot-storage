<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\Migrations;
use App\UserInterface\Console\RunMigrationsCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class RunMigrationsCommandTest extends KernelTestCase
{
    public function testAWatchGoesOnWhenALookBrokeOff(): void
    {
        // GIVEN
        $looks = 0;
        $migrations = self::createStub(MigrationRepository::class);
        self::getContainer()->set(MigrationRepository::class, $migrations);
        self::assertNotNull(self::$kernel);
        $command = new Application(self::$kernel)->find('app:migrations:run');
        $stopped = self::getContainer()->get(RunMigrationsCommand::class);
        self::assertInstanceOf(RunMigrationsCommand::class, $stopped);
        $migrations->method('open')->willReturnCallback(static function () use (&$looks, $stopped): Migrations {
            if (++$looks === 1) {
                throw new \RuntimeException('The connection is lost.');
            }

            $stopped->handleSignal(\SIGTERM);

            return new Migrations();
        });
        $tester = new CommandTester($command);

        // WHEN
        $status = $tester->execute(['--watch' => true], ['capture_stderr_separately' => true]);

        // THEN
        self::assertSame([2, 0], [$looks, $status]);
        self::assertSame("The run broke off, and the next one goes on: The connection is lost.\n", $tester->getErrorOutput());
        self::assertGreaterThanOrEqual(256 * 1024 * 1024, ini_parse_quantity(\ini_get('memory_limit')));
    }
}
