<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Types\ChangeLookups;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\GetType;
use App\Application\Types\Port\TypeIndexes;
use App\Application\Types\SentLookups;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Lookup;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalGrowingTables;
use App\Infrastructure\Persistence\DbalTypeIndexes;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\TypeTableNames;
use App\Tests\Application\Types\Fake\RememberedChanges;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Index;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Process\Process;

final class ChangeLookupsTest extends ObjectsConformanceTestCase
{
    private const array FIRST = [['equal' => ['unit', 'group']]];

    private const array SECOND = [['equal' => ['unit', 'group']], ['equal' => ['group'], 'sort' => 'amount']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->define('sale', [
            ['name' => 'unit', 'kind' => 'text', 'max_length' => 20, 'filterable' => true],
            ['name' => 'group', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'amount', 'kind' => 'integer', 'filterable' => true],
        ]);

        foreach ([1, 2, 3] as $number) {
            $this->write($this->connection, 'sale', $number, '{"unit": "north", "group": 1, "amount": 5}');
        }
    }

    public function testATypeWithObjectsGetsLookupsAndLosesThem(): void
    {
        // WHEN
        $states = [];

        foreach ([self::FIRST, self::SECOND, self::SECOND, [self::SECOND[1]], []] as $lookups) {
            $this->change($lookups);
            $states[] = [$this->indexed(), $this->named()];
        }

        // THEN
        [$one, $two] = ['unit,group', 'group,amount'];
        self::assertSame([
            [["$one,id"], [$one]], [["$two,id", "$one,id"], [$one, $two]], [["$two,id", "$one,id"], [$one, $two]], [["$two,id"], [$two]], [[], []],
        ], $states);
    }

    public function testWhatWasInterruptedIsFinishedByRepeatingIt(): void
    {
        // GIVEN
        $breaking = new class (new DbalTypeIndexes($this->connection)) implements TypeIndexes {
            public function __construct(private readonly TypeIndexes $indexes) {}

            public function refuseSharedValues(TypeDefinition $definition, MajorVersion $major): void {}

            public function build(TypeDefinition $definition, MajorVersion $major): void
            {
                $this->indexes->build($definition, $major);

                throw new \RuntimeException('Interrupted.');
            }

            public function dropOthers(TypeDefinition $definition, MajorVersion $major): void {}
        };

        try {
            $this->change(self::FIRST, indexes: $breaking);
            self::fail('Nothing interrupted it.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Interrupted.', $exception->getMessage());
        }

        $between = $this->named();

        // WHEN
        $this->change(self::FIRST);

        // THEN
        self::assertSame([[], ['unit,group'], ['unit,group,id']], [$between, $this->named(), $this->indexed()]);
    }

    public function testAnIndexThatWasLeftHalfBuiltIsBuiltAgain(): void
    {
        // GIVEN
        $lookup = new TypeDefinitionParser()->parseLookups($this->definition(), self::json(self::FIRST));
        $name = TypeTableNames::lookup('data_sale_v1', array_first(iterator_to_array($lookup)) ?? self::fail('There is no lookup.'));

        // Only PostgreSQL leaves one behind.
        if ($this->isPostgreSql()) {
            try {
                // Three objects have the same values, so it breaks off.
                $this->connection->executeStatement(\sprintf('CREATE UNIQUE INDEX CONCURRENTLY %s ON data_sale_v1 (unit, "group")', $name));
                self::fail('Nothing interrupted it.');
            } catch (UniqueConstraintViolationException) {
                self::assertFalse($this->isValid($name));
            }
        }

        // WHEN
        $this->change(self::FIRST);

        // THEN
        self::assertSame(['unit,group,id'], $this->indexed());
        self::assertTrue($this->isValid($name));
    }

    public function testObjectsAreWrittenMeanwhileAndNoTypeIsChanged(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $refused = $written = null;

        // WHEN
        new DbalDefinitionLock($this->connection)->holdForLong(function () use ($other, &$refused, &$written): void {
            try {
                $this->change(self::FIRST, $other, seconds: 1);
            } catch (DefinitionLockTaken $exception) {
                $refused = $exception::class;
            }

            try {
                $written = $this->write($other, 'sale', 4, '{"unit": "south"}');
            } catch (WriteInterrupted) {
                $written = false;
            }
        });

        // THEN
        self::assertSame(DefinitionLockTaken::class, $refused);
        self::assertSame(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, $written);
        $this->change(self::FIRST, $other, seconds: 1);
        self::assertSame(['unit,group,id'], $this->indexed());
        $other->close();
    }

    public function testWhoeverWaitsDoesNotBreakTheBuild(): void
    {
        // GIVEN

        if ($this->isPostgreSql()) {
            $this->connection->executeStatement("CREATE FUNCTION slow(uuid) RETURNS boolean IMMUTABLE LANGUAGE plpgsql AS 'BEGIN PERFORM pg_sleep(0.5); RETURN true; END'");
        }

        $waiting = new Process(['php', '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $connection = Doctrine\DBAL\DriverManager::getConnection((new Doctrine\DBAL\Tools\DsnParser(['postgresql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'sqlite' => 'pdo_sqlite']))->parse($argv[1]));
            $connection->fetchOne('SELECT 1');
            echo 'ready';
            new App\Infrastructure\Persistence\DbalDefinitionLock($connection)->hold(static function (): void { echo ', held'; });
            PHP, (string) getenv('DATABASE_URL')]);

        // WHEN
        new DbalDefinitionLock($this->connection)->holdForLong(function () use ($waiting): void {
            $waiting->start();
            $waiting->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'ready'));
            usleep(300_000);

            // Longer than the second after which PostgreSQL looks for queries that wait for each other.
            if ($this->isPostgreSql()) {
                $this->connection->executeStatement('CREATE INDEX CONCURRENTLY lk_slow ON data_sale_v1 (slow(id))');
            }
        });
        $waiting->wait();

        // THEN
        self::assertSame('ready, held', $waiting->getOutput(), $waiting->getErrorOutput());
        self::assertTrue($this->isValid('lk_slow'));

        if ($this->isPostgreSql()) {
            $this->connection->executeStatement('DROP FUNCTION slow(uuid) CASCADE');
        }
    }

    public function testARefusedChangeLeavesTheConnectionAsItWas(): void
    {
        // GIVEN
        $settings = fn(): mixed => $this->isPostgreSql() ? $this->connection->fetchOne('SHOW lock_timeout') : null;
        $before = $settings();
        $other = $this->otherConnection();

        // WHEN
        new DbalDefinitionLock($other)->hold(function (): void {
            try {
                $this->change(self::FIRST, seconds: 0);
                self::fail('Both hold the lock.');
            } catch (DefinitionLockTaken) {
            }
        });

        // THEN
        self::assertSame([], $this->indexed());
        $this->change(self::FIRST);
        self::assertSame(['unit,group,id'], $this->indexed());
        self::assertSame($before, $settings());
        new DbalDefinitionLock($other, 0)->hold(static function (): void {});
        $other->close();
    }

    /** @param list<array{equal: list<string>, sort?: string}> $lookups */
    private function change(array $lookups, ?Connection $connection = null, int $seconds = 5, ?TypeIndexes $indexes = null): void
    {
        $connection ??= $this->connection;
        $types = new DbalTypeRepository($connection, new TypeDefinitionParser());
        new ChangeLookups(new GetType($types), new TypeDefinitionParser(), new DbalDefinitionLock($connection, $seconds), $types, new DbalGrowingTables($connection, $seconds), $indexes ?? new DbalTypeIndexes($connection), new MockClock(), new RememberedChanges())(new TypeName('sale'), new SentLookups(self::json($lookups)));
    }

    /** @return list<string> the columns of each index of a lookup */
    private function indexed(): array
    {
        $indexes = array_filter($this->connection->createSchemaManager()->introspectTable('data_sale_v1')->getIndexes(), static fn(Index $index): bool => TypeTableNames::isOfALookup($index->getName()));
        $columns = array_values(array_map(static fn(Index $index): string => implode(',', $index->getUnquotedColumns()), $indexes));
        sort($columns);

        return $columns;
    }

    /** @return list<string> the fields of each lookup of the stored type */
    private function named(): array
    {
        return array_values(array_map(static fn(Lookup $lookup): string => implode(',', array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($lookup->fields()))), iterator_to_array($this->definition()->lookups)));
    }

    private function isPostgreSql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    /** Only PostgreSQL has indexes that are not. */
    private function isValid(string $index): bool
    {
        return !$this->isPostgreSql() || $this->connection->fetchOne('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', [$index]) === true;
    }

    private function definition(): TypeDefinition
    {
        return new DbalTypeRepository($this->connection, new TypeDefinitionParser())->find(new TypeName('sale'))->definition ?? self::fail('The type is not there.');
    }

    /** @param list<array{equal: list<string>, sort?: string}> $lookups */
    private static function json(array $lookups): string
    {
        return json_encode(['lookups' => $lookups], \JSON_THROW_ON_ERROR);
    }
}
