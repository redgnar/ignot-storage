<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Application\Diagnostics\StoreCommand;
use App\Tests\UserInterface\Http\ApiTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class DiagnoseCommandTest extends ApiTestCase
{
    public function testAnEmptyStoreHasNothingToDo(): void
    {
        self::assertSame([0, "There is nothing to do.\n\nNo list has been counted yet.\n"], $this->diagnose());
    }

    public function testWhatIsSlowAndWhatDoesNotRunIsSaidInSentences(): void
    {
        // GIVEN
        $this->defineContract();
        $this->countLists();
        $this->connection()->executeStatement("UPDATE types SET created_at = '2020-01-01 00:00:00'");
        $this->runEveryCommand();
        $this->connection()->executeStatement("UPDATE command_runs SET ran_at = ? WHERE command = 'app:tables:refresh'", [gmdate('Y-m-d H:i:s', time() - 9 * 86400)]);

        // WHEN
        [$status, $text] = $this->diagnose();

        // THEN
        self::assertSame(1, $status);
        self::assertSame(<<<'TEXT'
            This does not work:
            - app:tables:refresh ran last 9 days ago. The database may choose the wrong index by old statistics. Run it once a night.

            These lists are slow, the most expensive first:
            - contract: status == ?, and by a profile unit == ?, in the order of ends_on. It took 0.44 s typically and 1.90 s at most, 1 240 times, 9 minutes in all.
              There are fewer than 10 000 objects, so no lookup is missing. The database is slow for another reason.

            No list has used these for 30 days, and every write pays for them:
            - contract: the lookup of year in the order of ends_on. The request below leaves it out.
            - contract: "filterable" of name. Without it, PUT /types/contract makes them cheaper to write, and refuses lists that compare them.

            To be sent to the management door. Each has all the lookups of its type:

            PUT /types/contract/lookups
            {"lookups":[]}

            Lists were read 1 243 times in the last 30 days or so. The slowest of 2 kinds typically took 0.50 s.
            Another one was slow, but read fewer than 20 times, which is too few to tell from a cold start.

            TEXT, $text);
    }

    public function testAProgramGetsTheSameFacts(): void
    {
        // GIVEN
        $this->defineContract();
        $this->countLists();

        // WHEN
        [$status, $json] = $this->diagnose('json');

        // THEN
        self::assertSame(0, $status);
        $facts = (array) json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['at', 'works', 'troubles', 'types'], array_keys($facts));
        self::assertSame([true, []], [$facts['works'], $facts['troubles']]);
        $type = (array) ((array) $facts['types'])[0];
        self::assertSame(['contract', 2, 1243, 0.5, 1, [['equal' => ['year'], 'sort' => 'ends_on']], ['name'], ['method' => 'PUT', 'path' => '/types/contract/lookups', 'body' => ['lookups' => []]]], [
            $type['type'], $type['lists'], $type['calls'], $type['slowest_typical_seconds'], $type['slow_lists_with_too_few_calls'], $type['unused_lookups'], $type['unused_filterable'], $type['request'],
        ]);
        self::assertSame([
            'filter' => 'status == ?',
            'condition_of_profile' => 'unit == ?',
            'sort' => 'ends_on',
            'calls' => 1240,
            'total_seconds' => 540.0,
            'typical_seconds' => 0.44,
            'longest_seconds' => 1.9,
            'last_at' => gmdate(\DATE_ATOM, $this->at),
            'lookup' => null,
            'no_lookup_because' => 'few_objects',
            'condition_in_the_way' => null,
        ], ((array) $type['slow_lists'])[0]);
    }

    public function testAnotherFormatIsRefused(): void
    {
        self::assertSame(2, $this->diagnose('xml')[0]);
    }

    /** Whoever adds a command that has to be run regularly finds it missing here. */
    public function testEveryOtherCommandOfTheStoreLeavesItsTimeBehind(): void
    {
        // WHEN
        $this->runEveryCommand();

        // THEN
        $commands = array_diff(array_filter(array_keys($this->application()->all()), static fn(string $name): bool => str_starts_with($name, 'app:')), ['app:diagnose']);
        sort($commands);
        self::assertSame($commands, $this->connection()->fetchFirstColumn('SELECT command FROM command_runs ORDER BY command'));
    }

    /** @param array<string, string|true> $options */
    #[TestWith(['app:tables:refresh', ['--help' => true]])]
    #[TestWith(['app:migrations:run', ['--objects-per-second' => '-1']])]
    public function testWhoeverAsksForHelpOrIsRefusedRanNothing(string $command, array $options): void
    {
        // WHEN
        $this->application()->run(new ArrayInput(['command' => $command] + $options), new BufferedOutput());

        // THEN
        self::assertSame([], $this->connection()->fetchFirstColumn('SELECT command FROM command_runs'));
    }

    private int $at = 0;

    private function defineContract(): void
    {
        $fields = [];

        foreach (['unit' => 'integer', 'status' => 'integer', 'ends_on' => 'date', 'year' => 'integer', 'name' => 'integer'] as $name => $kind) {
            $fields[] = ['name' => $name, 'kind' => $kind, 'filterable' => true, 'classification' => 'public', 'description' => 'One.'];
        }

        $answer = $this->send('POST', '/types', json_encode(['name' => 'contract', 'description' => 'A contract.', 'fields' => $fields, 'lookups' => [['equal' => ['year'], 'sort' => 'ends_on']]], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $answer->getStatusCode(), (string) $answer->getContent());
        $this->connection()->executeStatement("UPDATE type_versions SET created_at = '2020-01-01 00:00:00'");
    }

    /** As the workers leave them: one list that is slow, one that was read three times, one from before the lookups changed. */
    private function countLists(): void
    {
        $this->at = time();
        $type = $this->connection()->fetchOne('SELECT id FROM types');
        $this->connection()->insert('list_counts', ['type_id' => $type, 'major' => 1, 'since' => '2020-01-01 00:00:00']);

        foreach ([
            ['{"field":"status","is":"=="}', '{"field":"unit","is":"=="}', 1240, 540_000_000, 1_900_000, 440_000],
            ['{"field":"unit","is":"in"}', 'null', 3, 1_500_000, 500_000, 500_000],
            ['{"field":"unit","is":"!="}', 'null', 0, 0, 0, 1],
        ] as $number => [$filter, $profile, $calls, $total, $longest, $typical]) {
            $this->connection()->insert('list_shapes', [
                'type_id' => $type,
                'major' => 1,
                'hash' => $number,
                'shape' => \sprintf('{"filter":%s,"profile":%s,"sort":"ends_on","descending":false}', $filter, $profile),
                'calls' => $calls,
                'total' => $total,
                'longest' => $longest,
                'logarithms' => $calls * log($typical),
                'first_at' => gmdate('Y-m-d H:i:s', $this->at),
                'last_at' => gmdate('Y-m-d H:i:s', $this->at),
                'faded_at' => gmdate('Y-m-d H:i:s', $this->at),
                'weight' => 1,
            ]);
        }
    }

    private function runEveryCommand(): void
    {
        foreach (StoreCommand::cases() as $command) {
            self::assertSame(0, $this->application()->run(new ArrayInput(['command' => $command->value]), new BufferedOutput()), $command->value);
        }
    }

    /** @return array{int, string} */
    private function diagnose(string $format = 'text'): array
    {
        $output = new BufferedOutput();
        $status = $this->application()->run(new ArrayInput(['command' => 'app:diagnose', '--format' => $format, '-v' => true]), $output);

        return [$status, $output->fetch()];
    }

    private function application(): Application
    {
        $application = new Application(self::$kernel ?? self::fail('There is no kernel.'));
        $application->setAutoExit(false);

        return $application;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
