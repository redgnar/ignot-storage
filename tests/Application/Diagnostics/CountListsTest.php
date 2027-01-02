<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics;

use App\Application\Diagnostics\CountLists;
use App\Application\Diagnostics\ListTally;
use App\Tests\Application\Diagnostics\Fake\KeptListStatistics;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CountListsTest extends TestCase
{
    private KeptListStatistics $statistics;

    private MockClock $clock;

    private CountLists $count;

    private CountedLists $lists;

    protected function setUp(): void
    {
        $this->statistics = new KeptListStatistics();
        $this->clock = new MockClock('2027-01-01 10:00:00');
        $this->count = new CountLists($this->statistics, $this->clock);
        $this->lists = new CountedLists();
    }

    public function testCountsAreWrittenAtMostEvery30Seconds(): void
    {
        // WHEN
        ($this->count)(null);
        ($this->count)($this->lists->list('unit == "a"', seconds: 0.5));
        ($this->count)($this->lists->list('unit == "b"', seconds: 0.1));
        $this->clock->sleep(29);
        ($this->count)($this->lists->list('unit == "c"', seconds: 0.4));
        ($this->count)($this->lists->list());

        // THEN
        self::assertSame([1, ['unit == ?, sort id' => 1]], [$this->statistics->times(), $this->statistics->written(0)]);

        // WHEN
        $this->clock->sleep(1);
        ($this->count)(null);

        // THEN
        self::assertSame(['unit == ?, sort id' => 2, 'no filter, sort id' => 1], $this->statistics->written(1));
        $tally = $this->statistics->last[0];
        self::assertSame([500_000, 400_000, '10:00:00', '10:00:29'], [$tally->total, $tally->longest, $tally->first->format('H:i:s'), $tally->last->format('H:i:s')]);
        self::assertEqualsWithDelta(200_000, exp($tally->logarithms / $tally->calls), 1);
        self::assertSame([['10:00:00', 30, 200], ['10:00:30', 30, 200]], $this->statistics->tidied);

        // WHEN
        $this->clock->sleep(60);
        ($this->count)(null);

        // THEN
        self::assertSame(2, $this->statistics->times(), 'There was nothing to write.');
    }

    public function testWhatCouldNotBeWrittenWaitsForTheNextTime(): void
    {
        foreach ([false, new \RuntimeException('The database is away.')] as $answer) {
            // GIVEN
            $this->setUp();
            $this->statistics->answer = $answer;
            $failed = 0;

            // WHEN
            for ($i = 0; $i < 3; ++$i) {
                try {
                    ($this->count)($this->lists->list());
                } catch (\RuntimeException) {
                    ++$failed;
                }
            }

            // THEN
            self::assertSame($answer === false ? 0 : 1, $failed, 'It is tried again after the pause only.');

            // WHEN
            $this->statistics->answer = true;
            $this->clock->sleep(30);
            ($this->count)($this->lists->list());

            // THEN
            self::assertSame([['no filter, sort id' => 4]], $this->statistics->written);
        }
    }

    public function testManyOddShapesDoNotDriveAFrequentOneOut(): void
    {
        // GIVEN
        $odd = [];

        for ($one = 1; $one <= 28; ++$one) {
            for ($other = $one + 1; $other <= 28; ++$other) {
                $odd[] = $this->lists->list(\sprintf('n%d == 1 and n%d == 2', $one, $other));
                $odd[] = $this->lists->list(\sprintf('n%d == 1 and n%d < 2', $one, $other));
            }
        }

        ($this->count)($this->lists->list());
        $other = new CountedLists('0195c1a2-7b3e-7f10-9c44-0000000000ff');
        ($this->count)($other->list());

        // WHEN
        foreach ($odd as $number => $list) {
            ($this->count)($list);

            // It begins when there are as many as there can be, each of them used twice.
            ($this->count)($number < CountLists::MOST ? $list : ($number % 3 === 0 ? $this->lists->list('unit == "a"', 'ends_on') : null));
        }

        $this->clock->sleep(30);
        ($this->count)(null);

        // THEN
        self::assertCount(756, $odd);
        self::assertCount(CountLists::MOST, $this->statistics->written(1));
        self::assertSame(152, $this->statistics->written(1)['unit == ?, sort ends_on'] ?? 0);
        self::assertArrayNotHasKey($other->type->id->value, array_flip(array_map(static fn(ListTally $one): string => $one->type->value, $this->statistics->last)));
        self::assertSame([[], [$other->type->id->value, $this->lists->type->id->value]], $this->statistics->leftOut);

        // WHEN
        $this->clock->sleep(30);
        ($this->count)($this->lists->list());

        // THEN
        self::assertSame([[], [$other->type->id->value, $this->lists->type->id->value], []], $this->statistics->leftOut);
    }
}
