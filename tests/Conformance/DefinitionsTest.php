<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Definitions\Apply\ApplyPlan;
use App\Application\Definitions\Apply\PlanDirectory;
use App\Application\Definitions\Apply\ProfileToSave;
use App\Application\Definitions\Apply\RunningMigration;
use App\Application\Definitions\Apply\StepToDo;
use App\Application\Definitions\Apply\TypeToChange;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\StoreAddress;
use App\Domain\Types\TypeName;
use App\Infrastructure\Definitions\HttpRemoteStores;
use App\Infrastructure\Definitions\LocalDefinitionDirectories;
use App\Tests\StoredAccess;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Index;
use Symfony\Component\Process\Process;

/** The commands as they are run, against a server. */
final class DefinitionsTest extends ObjectsConformanceTestCase
{
    private const string STORE = 'http://127.0.0.1:8099';

    private string $directory;

    private ?RunningServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/definitions-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        new Process(['rm', '-rf', $this->directory])->mustRun();
        parent::tearDown();
    }

    public function testWhatWasExportedIsNotWrittenAgain(): void
    {
        // GIVEN
        $this->plant();
        $this->server = new RunningServer('http.pool.num_workers=1');

        // WHEN
        $first = $this->execute('app:definitions:export');
        $files = $this->files();
        $second = $this->execute('app:definitions:export');

        // THEN
        self::assertSame([0, "written: types/contract.json\nwritten: types/unit.json\nwritten: profiles/staff.json\nLookups of the store that were left out (--with-lookups writes them): contract\nWritten: 3, as they were: 0\n"], $first);
        self::assertSame([0, "Lookups of the store that were left out (--with-lookups writes them): contract\nWritten: 0, as they were: 3\n"], $second);
        self::assertSame($files, $this->files());
        self::assertSame(['types/contract.json', 'types/unit.json', 'profiles/staff.json'], array_keys($files));
    }

    public function testAnotherStoreGetsTheSameStepByStep(): void
    {
        // GIVEN
        $this->plant();
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->execute('app:definitions:export');
        $files = $this->files();
        $stored = $this->server->answer('GET', '/definitions')[1];
        self::assertSame([[], ['kept' => ['contract'], 'lost' => []], [], []], $this->plan($files));

        $this->forget();
        $this->alsoDefined(new TypeName('unit'));
        $this->alsoDefined(new TypeName('contract'));
        // Nobody can define one of them as a whole before the other.
        $files['types/unit.json'] = $this->withField($files['types/unit.json'], self::field('newest', ['kind' => 'reference', 'to' => 'contract']));

        // WHEN
        $steps = $this->plan($files)[0];

        // THEN
        self::assertSame(['define contract', 'define unit', 'change contract', 'save staff'], array_map(static fn(mixed $step): string => \is_array($step) ? implode(' ', array_filter([$step['do'], $step['type'] ?? $step['profile']], is_string(...))) : '', $steps));
        $this->doAll($steps, $files);
        self::assertSame([[], ['kept' => [], 'lost' => []], [], []], $this->plan($files));
        self::assertSame(0, $this->execute('app:definitions:export')[0]);
        self::assertSame(array_keys($files), array_keys($this->files()));
        self::assertJsonStringEqualsJsonString($files['types/unit.json'], $this->files()['types/unit.json']);
        self::assertNotSame($stored, $this->server->answer('GET', '/definitions')[1]);
    }

    /** Two types that point at each other, and a profile of both. */
    public function testWhereverTheCommandIsStoppedTheNextOneDoesTheRest(): void
    {
        // GIVEN
        $this->plant();
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->execute('app:definitions:export');
        $path = $this->directory . '/types/unit.json';
        file_put_contents($path, $this->withField((string) file_get_contents($path), self::field('newest', ['kind' => 'reference', 'to' => 'contract'])));
        $ends = [];

        for ($done = 0; $done <= 4; ++$done) {
            $this->forget();
            $this->alsoDefined(new TypeName('unit'));
            $this->alsoDefined(new TypeName('contract'));
            $this->applyUntil($done);

            // WHEN
            $before = $this->execute('app:definitions:apply', '--check')[0];
            $applied = $this->execute('app:definitions:apply', '--yes');

            // THEN
            self::assertSame(0, $applied[0], $applied[1]);
            self::assertSame(4 - $done, substr_count($applied[1], 'now: '), $applied[1]);
            self::assertSame($done === 4 ? 0 : 1, $before);
            self::assertSame(0, $this->execute('app:definitions:apply', '--check')[0]);
            $ends[] = $this->server->answer('GET', '/definitions')[1];
        }

        self::assertCount(1, array_unique($ends), implode("\n", $ends));
    }

    public function testOfTwoPeopleTheSecondIsToldAndNothingIsWrittenOver(): void
    {
        // GIVEN
        $this->plant();
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->execute('app:definitions:export');
        $files = $this->files();
        $unit = $this->withField($files['types/unit.json'], self::field('phone', ['kind' => 'text']));
        $profile = '{"description": "Mine.", "types": {"unit": {}}}';
        file_put_contents($this->directory . '/types/unit.json', $unit);
        file_put_contents($this->directory . '/profiles/staff.json', $profile);
        $plan = new PlanDirectory(new HttpRemoteStores(''), new LocalDefinitionDirectories())($address = new StoreAddress(self::STORE), new DirectoryPath($this->directory));
        $theirs = [
            ['/types/unit', $this->withField($files['types/unit.json'], self::field('fax', ['kind' => 'text']))],
            ['/profiles/staff', '{"description": "Theirs.", "types": {"contract": {}}}'],
        ];

        foreach ($theirs as [$uri, $body]) {
            self::assertSame(204, $this->server->answer('PUT', $uri, $body)[0]);
        }

        $stored = $this->server->answer('GET', '/definitions')[1];
        $refused = [];

        // WHEN
        foreach ($plan->steps as $step) {
            try {
                iterator_to_array($step->doIn(new HttpRemoteStores('')->at($address)), false);
            } catch (StoreHasChanged) {
                $refused[] = $step::class;
            }
        }

        // THEN
        self::assertSame([TypeToChange::class, ProfileToSave::class], $refused);
        self::assertSame($stored, $this->server->answer('GET', '/definitions')[1]);
    }

    public function testOfManyWhoCreateOneProfileOnlyOneIsTheFirst(): void
    {
        // GIVEN
        $this->define('unit', [self::field('name', ['kind' => 'text'], 'public')]);
        $this->server = new RunningServer('http.pool.num_workers=4');
        $statuses = [];

        for ($round = 0; $round < 40; ++$round) {
            // WHEN
            $statuses[] = $this->server->writeAtOnce(array_map(
                static fn(int $writer): array => ['/profiles/staff_' . $round, \sprintf('{"description": "Of %d.", "types": {"unit": {}}}', $writer), 'PUT', 'Expected-Revision: 0'],
                range(1, 4),
            ), static function (): void {});
        }

        // THEN
        self::assertEquals([201 => 40, 412 => 120], array_count_values(array_merge(...$statuses)));
        self::assertEquals([1], $this->connection->fetchFirstColumn('SELECT DISTINCT revision FROM profiles'));
    }

    public function testAProfileThatWasDeletedIsMadeAgain(): void
    {
        // GIVEN
        $this->plant();
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->execute('app:definitions:export');
        self::assertSame(204, $this->server->answer('DELETE', '/profiles/staff')[0]);

        // WHEN
        $applied = $this->execute('app:definitions:apply', '--yes');

        // THEN
        self::assertSame(0, $applied[0], $applied[1]);
        self::assertStringContainsString("now: create the profile staff\nDone.\n", $applied[1]);
    }

    public function testAMigrationThatWasAbandonedIsDoneAgainAndNotExported(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->writeMigrations();
        $this->plantOld();
        $this->applyUntil(1);
        $id = $this->connection->fetchOne('SELECT id FROM migration_jobs');
        self::assertIsString($id);
        self::assertSame(204, $this->server->answer('DELETE', '/types/unit/migrations/' . $id)[0]);

        // WHEN
        $this->applyUntil(null);

        // THEN
        self::assertSame(0, $this->execute('app:definitions:apply', '--check')[0]);
        self::assertSame(['abandoned', 'switched', 'switched'], $this->connection->fetchFirstColumn('SELECT state FROM migration_jobs ORDER BY id'));
        self::assertSame(['{"depth":1,"twice":2}', '{"depth":2,"twice":4}', '{"depth":3,"twice":6}'], $this->stateOfUnit()[1]);

        // WHEN
        $exported = $this->execute('app:definitions:export');

        // THEN
        self::assertSame(0, $exported[0]);
        self::assertStringEndsWith("Written: 0, as they were: 5\n", $exported[1]);
    }

    /** As it is when somebody has saved it for a field that went since. */
    public function testAProfileThatOpenedNothingBeforeStopsNoMigration(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->writeMigrations();
        $this->plantOld();
        $this->applyUntil(null);
        StoredAccess::in(self::getContainer())->token('closed', ['unit' => ['fields' => ['height' => 'show']]]);
        $last = $this->unit(self::field('deep', ['kind' => 'integer', 'filterable' => true], 'public'));
        $this->put('types/unit.json', $last);
        $this->put('profiles/staff.json', ['description' => 'For a test.', 'types' => ['unit' => ['fields' => ['deep' => 'show']]]]);
        $this->put('migrations/unit/11.json', ['definition' => $last, 'steps' => [['rename' => ['from' => 'depth', 'to' => 'deep']], ['remove' => ['field' => 'remark']], ['remove' => ['field' => 'twice']]]]);

        // WHEN
        $check = $this->execute('app:definitions:apply', '--check');

        // THEN
        self::assertSame(1, $check[0], $check[1]);
        self::assertStringContainsString("tried with 3 objects of unit: all pass\n", $check[1]);
    }

    /** Stopped before each step, and while each migration waits for the command that does it. */
    public function testAStoreTwoMigrationsBehindCatchesUpWhereverItIsStopped(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->writeMigrations();
        $ends = [];

        for ($stop = 0; $stop <= 6; ++$stop) {
            $this->plantOld();
            $this->applyUntil($stop);

            // WHEN
            [$before, $shown] = $this->execute('app:definitions:apply', '--check');
            self::assertSame($stop === 6 ? 0 : 1, $before, $shown);

            if ($stop === 1) {
                $this->applyWithItsCommands();
            } else {
                $this->applyUntil(null);
            }

            // THEN
            self::assertSame(0, $this->execute('app:definitions:apply', '--check')[0]);
            $ends[] = $this->stateOfUnit();
        }

        // The profile is saved once in each of them, and so has the same revision.
        self::assertEquals(array_fill(0, 7, $ends[0]), $ends);
        self::assertSame(['{"depth":1,"twice":2}', '{"depth":2,"twice":4}', '{"depth":3,"twice":6}'], $ends[0][1]);
        self::assertEquals([[1, 0], [2, 0], [2, 1], [3, 0]], $ends[0][2]);
        self::assertStringContainsString('"lookups":[{"equal":["rank"],"sort":"depth"}]', $this->server->answer('GET', '/definitions')[1]);
    }

    public function testAnExportTakesAnOlderStoreTheSameWay(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->writeMigrations();
        $this->plantOld();
        $this->applyUntil(null);
        $staging = $this->stateOfUnit();
        $known = $this->execute('app:definitions:export');
        $types = json_decode((string) file_get_contents($this->directory . '/types/unit.json'));
        new Process(['rm', '-rf', $this->directory])->mustRun();

        // WHEN
        $first = $this->execute('app:definitions:export');
        $files = $this->files();
        $planned = $this->execute('app:definitions:apply', '--check');
        $second = $this->execute('app:definitions:export');
        $this->plantOld();
        $this->applyUntil(null);

        // THEN
        self::assertSame([0, 0, 0, 0], [$known[0], $first[0], $planned[0], $second[0]], $known[1] . $first[1] . $planned[1] . $second[1]);
        self::assertStringEndsWith("Written: 0, as they were: 5\n", $known[1]);
        self::assertSame(['migrations/unit/01-in-place.json', 'migrations/unit/02-migration.json', 'migrations/unit/03-in-place.json', 'migrations/unit/04-migration.json', 'profiles/staff.json', 'types/unit.json'], self::sorted(array_keys($files)));
        self::assertStringEndsWith("Written: 0, as they were: 6\n", $second[1]);
        self::assertEquals($types, json_decode($files['types/unit.json']));
        self::assertStringNotContainsString('lookups', implode('', $files));
        self::assertEquals($staging, $this->stateOfUnit());
        self::assertSame(['{"depth":1,"twice":2}', '{"depth":2,"twice":4}', '{"depth":3,"twice":6}'], $staging[1]);
    }

    public function testAMigrationThatCannotPassIsNotStarted(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->plantOld();
        $strict = $this->unit(self::field('height', ['kind' => 'integer', 'max' => 2, 'filterable' => true]));
        $this->put('types/unit.json', $strict);
        $this->put('migrations/unit/1.json', ['definition' => $strict, 'steps' => [['set' => ['field' => 'height', 'value' => 'old.height']]]]);

        // WHEN
        $check = $this->execute('app:definitions:apply', '--check');
        $applied = $this->execute('app:definitions:apply', '--yes', '--with-migrations');

        // THEN
        self::assertSame([2, 2], [$check[0], $applied[0]]);
        self::assertStringContainsString("tried with 3 objects of unit: it cannot be done\n", $check[1]);
        self::assertStringEndsWith("The migration of the type unit was not started.\n", $applied[1]);
        self::assertCount(0, $this->connection->fetchFirstColumn('SELECT id FROM migration_jobs'));
    }

    /** As a server leaves it that stops between the two. */
    public function testAChangeThatBrokeOffAfterItsDefinitionWasSavedIsFinished(): void
    {
        // GIVEN
        $this->plant();
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->execute('app:definitions:export');
        $index = array_find($this->connection->createSchemaManager()->introspectTable('data_contract_v1')->getIndexes(), static fn(Index $one): bool => $one->getUnquotedColumns()[0] === 'number');
        self::assertNotNull($index);
        $this->connection->executeStatement(\sprintf('DROP INDEX %s%s', $index->getObjectName()->toString(), $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' ON data_contract_v1' : ''));
        $steps = $this->plan($this->files())[0];

        // WHEN
        $this->doAll($steps, $this->files());

        // THEN
        self::assertSame([['its tables are not what the definition says']], array_column($steps, 'differences'));
        self::assertSame([], $this->plan($this->files())[0]);
    }

    /**
     * @param array<string, string> $files
     *
     * @return array{array<mixed>, mixed, array<mixed>, mixed} the steps, the lookups, what only the store has and the findings
     */
    private function plan(array $files): array
    {
        $sent = ['types' => new \stdClass(), 'profiles' => new \stdClass()];

        foreach ($files as $path => $text) {
            $sent[\dirname($path)]->{basename($path, '.json')} = json_decode($text, flags: \JSON_THROW_ON_ERROR);
        }

        [$status, $body] = $this->server?->answer('POST', '/definitions/plan', json_encode($sent, \JSON_THROW_ON_ERROR)) ?? self::fail('No server.');
        self::assertSame(200, $status, $body);
        $plan = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($plan);

        return [(array) $plan['steps'], $plan['lookups'], array_filter((array) $plan['only_in_the_store'], static fn(mixed $names): bool => $names !== []), $plan['findings']];
    }

    /**
     * By the requests somebody without the command would send.
     *
     * @param array<mixed> $steps
     * @param array<string, string> $files
     */
    private function doAll(array $steps, array $files): void
    {
        foreach ($steps as $step) {
            self::assertIsArray($step);
            $name = $step['type'] ?? $step['profile'] ?? null;
            self::assertIsString($name);
            $body = isset($step['definition']) ? json_encode($step['definition'], \JSON_THROW_ON_ERROR) : $files[(isset($step['type']) ? 'types/' : 'profiles/') . $name . '.json'];
            [$status, $answer] = $this->server?->answer(...match ($step['do']) {
                'define' => ['POST', '/types', $body],
                'change' => ['PUT', '/types/' . $name, $body],
                'save' => ['PUT', '/profiles/' . $name, $body],
                default => self::fail('There is no such step.'),
            }) ?? self::fail('No server.');
            self::assertLessThan(300, $status, $answer);
        }
    }

    private function plantOld(): void
    {
        $this->forget();
        $this->define('unit', [self::field('height', ['kind' => 'integer', 'filterable' => true], 'public'), self::field('rank', ['kind' => 'integer', 'filterable' => true])], lookups: [['equal' => ['rank'], 'sort' => 'height']]);
        StoredAccess::in(self::getContainer())->token('staff', ['unit' => ['fields' => ['height' => 'show']]]);

        foreach ([1, 2, 3] as $height) {
            $this->write($this->connection, 'unit', $height, \sprintf('{"height": %d}', $height));
        }
    }

    /** @return array{mixed, list<string|null>, list<list<mixed>>} what is defined, the objects and the versions */
    private function stateOfUnit(): array
    {
        return [
            json_decode($this->server?->answer('GET', '/definitions')[1] ?? ''),
            array_map(fn(int $number): ?string => $this->contentOf('unit', $number), [1, 2, 3]),
            $this->connection->fetchAllNumeric('SELECT major, minor FROM type_versions ORDER BY major, minor'),
        ];
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    private function writeMigrations(): void
    {
        $field = static fn(string $name, string $class = 'public'): array => self::field($name, ['kind' => 'integer', 'filterable' => true], $class);
        $this->put('migrations/unit/01-width.json', ['definition' => $this->unit($field('width')), 'steps' => [['rename' => ['from' => 'height', 'to' => 'width']]]]);
        $this->put('migrations/unit/02-in-place.json', $this->unit($field('width'), $field('note')));
        $this->put('migrations/unit/10-depth.json', ['definition' => $this->unit($field('depth'), $field('remark'), $field('twice')), 'steps' => [['rename' => ['from' => 'width', 'to' => 'depth']], ['rename' => ['from' => 'note', 'to' => 'remark']], ['set' => ['field' => 'twice', 'value' => 'old.width * 2']]]]);
        $this->put('types/unit.json', $this->unit($field('depth'), $field('remark'), $field('twice')));
        $this->put('profiles/staff.json', ['description' => 'For a test.', 'types' => ['unit' => ['fields' => ['depth' => 'show']]]]);
    }

    /** @param int|null $stop how often it goes on, null for to the end */
    private function applyUntil(?int $stop): void
    {
        [$stores, $address] = [new HttpRemoteStores(''), new StoreAddress(self::STORE)];
        $plan = new PlanDirectory($stores, new LocalDefinitionDirectories())($address, new DirectoryPath($this->directory));
        $done = 0;

        foreach (new ApplyPlan($stores)($address, $plan) as $news) {
            $waits = $news instanceof RunningMigration && !$news->isSwitched();

            if (($waits || $news instanceof StepToDo) && $done++ === $stop) {
                return;
            }

            if ($waits) {
                new Process(['php', 'bin/console', 'app:migrations:run'], \dirname(__DIR__, 2))->mustRun();
            }
        }
    }

    private function applyWithItsCommands(): void
    {
        $worker = new Process(['php', 'bin/console', 'app:migrations:run', '--watch'], \dirname(__DIR__, 2), timeout: null);
        $worker->start();

        try {
            [$status, $said] = $this->execute('app:definitions:apply', '--yes', '--with-migrations');
        } finally {
            $worker->stop();
        }

        self::assertSame(0, $status, $said);
        self::assertStringContainsString("now: wait for the migration of the type unit, which has been started already\n", $said);
    }

    /**
     * @param array<string, mixed> ...$fields
     *
     * @return array<string, mixed>
     */
    private function unit(array ...$fields): array
    {
        return ['name' => 'unit', 'description' => 'For a test.', 'fields' => [...$fields, self::field('rank', ['kind' => 'integer', 'filterable' => true])]];
    }

    /** @param array<string, mixed> $content */
    private function put(string $path, array $content): void
    {
        @mkdir(\dirname($this->directory . '/' . $path), recursive: true);
        file_put_contents($this->directory . '/' . $path, json_encode($content, \JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $field */
    private function withField(string $definition, array $field): string
    {
        $document = json_decode($definition, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $document['fields'] = [...(array) $document['fields'], $field];

        return json_encode($document, \JSON_THROW_ON_ERROR);
    }

    private function plant(): void
    {
        $this->define('unit', [
            self::field('name', ['kind' => 'text', 'max_length' => 20, 'filterable' => true], 'public'),
            self::field('place', ['kind' => 'structure', 'fields' => [self::field('city', ['kind' => 'text']), self::field('height', ['kind' => 'decimal', 'precision' => 6, 'scale' => 2, 'min' => 0.5])]]),
        ]);
        $this->define('contract', [
            self::field('number', ['kind' => 'integer', 'filterable' => true, 'min' => 1], 'public'),
            self::field('unit', ['kind' => 'reference', 'to' => 'unit', 'filterable' => true, 'on_delete' => 'clear']),
            self::field('state', ['kind' => 'choice', 'options' => ['1', '01']]),
            self::field('tags', ['kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 5]]),
        ], versioned: true, lookups: [['equal' => ['unit'], 'sort' => 'number']]);
        StoredAccess::in(self::getContainer())->token('staff', ['unit' => ['classifications' => ['public' => 'show']], 'contract' => ['fields' => ['state' => 'show']]]);
    }

    /**
     * @param array<string, mixed> $kind
     *
     * @return array<string, mixed>
     */
    private static function field(string $name, array $kind, string $classification = 'internal'): array
    {
        return ['name' => $name, 'classification' => $classification, 'description' => 'A field.'] + $kind;
    }

    /** @return array{int|null, string} */
    private function execute(string $command, string ...$options): array
    {
        $process = new Process(['php', 'bin/console', $command, $this->directory, '--store=' . self::STORE, ...$options], \dirname(__DIR__, 2), ['SHELL_VERBOSITY' => '0']);
        $process->run();

        return [$process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /** @return array<string, string> */
    private function files(): array
    {
        $files = [];

        foreach (['types', 'profiles', 'migrations/unit'] as $kind) {
            foreach ((array) glob($this->directory . '/' . $kind . '/*') as $path) {
                $files[$kind . '/' . basename((string) $path)] = (string) file_get_contents((string) $path);
            }
        }

        return $files;
    }
}
