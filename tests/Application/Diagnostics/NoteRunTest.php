<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics;

use App\Application\Diagnostics\NoteRun;
use App\Application\Diagnostics\StoreCommand;
use App\Tests\Application\Diagnostics\Fake\KeptRuns;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class NoteRunTest extends TestCase
{
    public function testACommandThatGoesOnIsNotedOnceAMinute(): void
    {
        // GIVEN
        $runs = new KeptRuns();
        $clock = new MockClock('2027-01-01 10:00:00');
        $note = new NoteRun($runs, $clock);

        // WHEN
        for ($second = 0; $second <= 120; $second += 5) {
            $note->whileRunning(StoreCommand::RunMigrations, $second === 120);
            $clock->sleep(5);
        }

        // THEN
        self::assertSame(3, $runs->kept);
        $last = $runs->last(StoreCommand::RunMigrations);
        self::assertSame(['10:02:00', true], [$last?->at->format('H:i:s'), $last?->hasFailed]);
    }

    public function testACommandDoesNotFailBecauseItsRunCannotBeNoted(): void
    {
        // GIVEN
        $runs = new KeptRuns();
        $runs->breaks = true;

        // WHEN
        new NoteRun($runs, new MockClock())(StoreCommand::PurgeFiles, false);

        // THEN
        self::assertSame(0, $runs->kept);
    }
}
