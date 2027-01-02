<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Application\Metrics\MigrationMeasures;
use App\Application\Metrics\Port\Metrics;
use App\Application\Metrics\Port\UpkeepReader;
use App\Tests\Application\Metrics\Fake\KeptMetrics;
use App\Tests\UserInterface\Http\ApiTestCase;
use App\UserInterface\Console\MeasureUpkeepCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MeasureUpkeepCommandTest extends ApiTestCase
{
    public function testItGoesOnWhenALookBrokeOff(): void
    {
        // GIVEN
        $looks = 0;
        $metrics = new KeptMetrics();
        $upkeep = self::createStub(UpkeepReader::class);
        self::getContainer()->set(Metrics::class, $metrics);
        self::getContainer()->set(UpkeepReader::class, $upkeep);
        $stopped = self::getContainer()->get(MeasureUpkeepCommand::class);
        self::assertInstanceOf(MeasureUpkeepCommand::class, $stopped);
        $upkeep->method('migrations')->willReturnCallback(static function () use (&$looks, $stopped): MigrationMeasures {
            if (++$looks === 1) {
                throw new \RuntimeException('The connection is lost.');
            }

            $stopped->handleSignal(\SIGINT);

            return new MigrationMeasures();
        });
        $tester = self::tester();

        // WHEN
        $status = $tester->execute(['--every' => 1], ['capture_stderr_separately' => true]);

        // THEN
        self::assertSame([2, Command::SUCCESS], [$looks, $status]);
        self::assertSame("The upkeep was not measured: The connection is lost.\n", $tester->getErrorOutput());
        self::assertCount(1, $metrics->upkeep);
    }

    public function testItNeedsNoRoadRunner(): void
    {
        // GIVEN
        $tester = self::tester();

        // THEN
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame('', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['--every' => -1]));
    }

    private static function tester(): CommandTester
    {
        self::assertNotNull(self::$kernel);

        return new CommandTester(new Application(self::$kernel)->find('app:metrics:upkeep'));
    }
}
