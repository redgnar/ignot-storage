<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleTypes;
use App\Application\Migrations\MigrationProgress;
use App\Application\Objects\ListObjects;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ReadSelection;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalMigrationLock;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Tests\Application\Access\Readers;
use App\Tests\StoredAccess;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Process\Process;

/** Readers, workers and signals while a migration runs. */
final class MigrationBesideOthersTest extends ObjectsConformanceTestCase
{
    private const array TITLE = ['name' => 'title', 'kind' => 'text', 'max_length' => 50];

    private ?RunningServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testAWorkerReadsAllTheTimeAndFollowsTheSwitch(): void
    {
        // GIVEN
        $this->define('contract', [self::TITLE]);
        $this->write($this->connection, 'contract', 1, '{"title":"one"}');
        $token = StoredAccess::in(self::getContainer())->token('everything', ['contract' => ['classifications' => ['public' => 'show']]]);
        $this->server = new RunningServer('http.pool.num_workers=1');
        $worker = $this->server->workers();
        $object = '/objects/contract/' . self::id(1);
        $first = $this->server->answer('GET', $object, token: $token)[1];
        $body = json_encode(['definition' => ['name' => 'contract', 'description' => 'A type.', 'fields' => [self::described(['name' => 'name', 'kind' => 'text', 'max_length' => 50])]], 'steps' => [['rename' => ['from' => 'title', 'to' => 'name']]]], \JSON_THROW_ON_ERROR);

        // WHEN
        [$status, $answer] = $this->server->answer('POST', '/types/contract/migrations', $body);
        $answers = [];

        foreach (new Migrator($this->connection)->steps() as $progress) {
            self::assertNull($progress->failure);
            $isSwitched = $progress->migration->state === MigrationState::Switched;
            $answers[] = [
                $isSwitched,
                $this->server->answer('GET', $object, token: $token)[1] === ($isSwitched ? str_replace('"title"', '"name"', $first) : $first),
                $this->server->answer('GET', '/objects/contract', token: $token)[0],
                $this->server->answer('PUT', $object, $isSwitched ? '{"name":"one"}' : '{"title":"two"}')[0],
                $this->server->answer('POST', '/types/contract/migrations', $body)[0],
            ];
        }

        // THEN
        self::assertSame(202, $status);
        self::assertSame([[false, true, 200, 409, 409], [true, true, 200, 204, 422]], array_values(array_unique($answers, \SORT_REGULAR)));
        self::assertStringContainsString('"state":"switched"', $this->server->answer('GET', '/types/contract/migrations/' . self::idIn($answer))[1]);
        self::assertSame($worker, $this->server->workers());
    }

    /** What was read before the switch is not mixed with what is there after it. */
    public function testAReaderThatWasOvertakenGetsOneVersion(): void
    {
        // GIVEN
        $this->define('unit', [self::TITLE]);
        $this->write($this->connection, 'unit', 1, '{}');
        $this->define('contract', [self::TITLE, ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit']]);
        $this->write($this->connection, 'contract', 1, \sprintf('{"title":"one","unit":"%s"}', self::id(1)));
        $this->start([['name' => 'unit', 'kind' => 'reference', 'to' => 'unit']]);
        $other = $this->otherConnection();
        $reader = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());
        $isOvertaken = false;
        $reader->afterTheFirst = function () use ($other, &$isOvertaken): void {
            foreach (new Migrator($other, seconds: 1)->steps() as $progress) {
                $isOvertaken = $progress->migration->state === MigrationState::Switched;
            }
        };

        // WHEN
        $page = $this->listObjects(self::reader($reader))(Readers::ofAll('contract', 'unit'), new TypeName('contract'), new ListParameters('*,unit{title}', '', '', '', new PageSize(10)));

        // THEN
        self::assertTrue($isOvertaken);
        self::assertSame(\sprintf('{"title":"one","unit":"%s"}', self::id(1)), $page->objects->last()?->view->content->toJson());
        $other->close();
        $reader->close();
    }

    /** One that read the definition of the type, and then is late, begins again. */
    public function testAReaderThatIsLateReadsTheNewVersion(): void
    {
        // GIVEN
        $this->define('contract', [self::TITLE]);
        $this->write($this->connection, 'contract', 1, '{"title":"one"}');
        $this->start([]);
        $late = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());
        $late->afterTheFirst = fn() => new Migrator($this->connection)->run();

        // WHEN
        $page = new ListObjects(new VisibleTypes(new GetType(new DbalTypeRepository($late, new TypeDefinitionParser()))), $this->selections(), new ReadSelection(self::reader($this->connection)))(Readers::ofAll('contract', 'unit'), new TypeName('contract'), new ListParameters('', '', '', '', new PageSize(10)));
        $late->close();

        // THEN
        self::assertSame('{"name":"one"}', $page->objects->last()?->view->content->toJson());
    }

    public function testALongReaderHoldsUpOnlyTheRemovalOfTheFormerTables(): void
    {
        // GIVEN
        $this->define('contract', [self::TITLE]);
        $this->write($this->connection, 'contract', 1, '{"title":"one"}');
        $reader = $this->otherConnection();
        $id = $this->start([]);

        $reader->beginTransaction();
        $reader->fetchAllAssociative('SELECT * FROM data_contract_v1');
        $reader->fetchAllAssociative('SELECT * FROM types');

        // WHEN
        new Migrator($this->connection, seconds: 1)->run();
        $failures = array_filter(array_map(static fn(MigrationProgress $one): ?\Exception => $one->failure, iterator_to_array(new Migrator($this->connection, new MockClock('2027-02-01'), 1)->steps(), false)));

        // THEN
        // Readers of SQLite have the file as it was.
        self::assertCount($this->isSqlite() ? 0 : 1, $failures);
        self::assertSame(MigrationState::Switched, new Migrator($this->connection)->find('contract', $id)->state);
        self::assertSame('{"name":"one"}', $this->contentOf('contract', 1));

        // WHEN
        $reader->rollBack();
        $reader->close();
        new Migrator($this->connection, new MockClock('2027-02-01'))->run();

        // THEN
        self::assertArrayNotHasKey('data_v1', $this->tables('contract'));
    }

    /** Killed at any moment, and stopped as an operator stops it. */
    #[TestWith([\SIGKILL, 128 + \SIGKILL])]
    #[TestWith([\SIGTERM, 0])]
    public function testTheCommandGoesOnWhereItWasStopped(int $signal, int $code): void
    {
        // GIVEN
        $this->define('contract', [self::TITLE, ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 10, 'filterable' => true]]]);
        $quiet = $this->otherConnection();
        array_map(fn(int $number): bool => $this->write($quiet, 'contract', $number, \sprintf('{"title":"%d","tags":["a","b"]}', $number)), range(1, 1300));
        $quiet->close();
        $id = $this->start([['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 10]]]);
        $places = $codes = [];

        // WHEN
        for ($run = 1; $run <= 2; ++$run) {
            $process = $this->command('--objects-per-second=1000');
            $process->start();
            $until = microtime(true) + 60;

            while ($this->job($id)->copied < $run * 500 && $process->isRunning() && microtime(true) < $until) {
                usleep(5_000);
            }

            $process->signal($signal);
            $process->wait();
            $places[] = $this->job($id)->copied;
            $codes[] = $process->getExitCode();
            $this->waitForTheLock();
        }

        // THEN
        self::assertSame([500, 1000], $places);
        self::assertSame([$code, $code], $codes);

        // WHEN
        $last = $this->command();
        $last->mustRun();

        // THEN
        self::assertStringContainsString('1300 of 1300 objects copied, 0 do not pass', $last->getOutput());
        self::assertSame(MigrationState::Switched, $this->job($id)->state);
        self::assertEquals([1300, 2600], [$this->connection->fetchOne('SELECT COUNT(*) FROM data_contract_v2'), $this->connection->fetchOne('SELECT COUNT(*) FROM data_contract_v2_tags')]);
        self::assertSame('{"name":"1300","tags":["a","b"]}', $this->contentOf('contract', 1300));
    }

    public function testTheCommandWaitsForMigrationsUntilItIsStopped(): void
    {
        // GIVEN
        $this->define('contract', [self::TITLE]);
        $process = $this->command('--watch');
        $process->start();
        usleep(300_000);
        $id = $this->start([]);
        $until = microtime(true) + 60;

        // WHEN
        while ($this->job($id)->state !== MigrationState::Switched && $process->isRunning() && microtime(true) < $until) {
            usleep(20_000);
        }

        $isRunning = $process->isRunning();
        $process->signal(\SIGTERM);
        $process->wait();

        // THEN
        self::assertTrue($isRunning, $process->getErrorOutput());
        self::assertSame([MigrationState::Switched, 0], [$this->job($id)->state, $process->getExitCode()]);
    }

    /** @param list<array<string, mixed>> $rest the fields beside the one that gets another name */
    private function start(array $rest): MigrationId
    {
        return new Migrator($this->connection)->start(['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), [['name' => 'name'] + self::TITLE, ...$rest])], [['rename' => ['from' => 'title', 'to' => 'name']]]);
    }

    private function job(MigrationId $id): Migration
    {
        return new Migrator($this->connection)->find('contract', $id);
    }

    /** A database notices a moment later that the process is gone, and a run passes over what is locked. */
    private function waitForTheLock(): void
    {
        $lock = new DbalMigrationLock($this->connection);
        $type = new TypeName('contract');
        $until = microtime(true) + 60;

        while (!$lock->take($type)) {
            self::assertLessThan($until, microtime(true));
            usleep(5_000);
        }

        $lock->release($type);
    }

    private function command(string ...$options): Process
    {
        return new Process([\PHP_BINARY, 'bin/console', 'app:migrations:run', ...$options], \dirname(__DIR__, 2), ['SHELL_VERBOSITY' => '0'], timeout: 120);
    }

    private function isSqlite(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
    }

    private static function idIn(string $answer): string
    {
        $answer = json_decode($answer, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsString($answer['id'] ?? null);

        return $answer['id'];
    }
}
