<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Types\ChangeLookups;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\GetType;
use App\Application\Types\Port\LookupIndexes;
use App\Application\Types\SentLookups;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Lookup;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalLookupIndexes;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\TypeTableNames;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Index;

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
        $breaking = new class (new DbalLookupIndexes($this->connection)) implements LookupIndexes {
            public function __construct(private readonly LookupIndexes $indexes) {}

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
        if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Only PostgreSQL leaves one behind.');
        }

        // GIVEN
        $lookup = new TypeDefinitionParser()->parseLookups($this->definition(), self::json(self::FIRST));
        $name = TypeTableNames::lookup('data_sale_v1', array_first(iterator_to_array($lookup)) ?? self::fail('There is no lookup.'));

        try {
            // Three objects have the same values, so it breaks off.
            $this->connection->executeStatement(\sprintf('CREATE UNIQUE INDEX CONCURRENTLY %s ON data_sale_v1 (unit, "group")', $name));
            self::fail('Nothing interrupted it.');
        } catch (UniqueConstraintViolationException) {
        }

        $left = $this->connection->fetchOne('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', [$name]);

        // WHEN
        $this->change(self::FIRST);

        // THEN
        self::assertSame([false, true], [$left, $this->connection->fetchOne('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', [$name])]);
        self::assertSame(['unit,group,id'], $this->indexed());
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

    public function testALockThatWasRefusedLeavesTheConnectionAsItWas(): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Only PostgreSQL locks for the session.');
        }

        // GIVEN
        $before = $this->connection->fetchOne('SHOW lock_timeout');

        // WHEN
        $this->change(self::FIRST);

        // THEN
        self::assertSame($before, $this->connection->fetchOne('SHOW lock_timeout'));
        self::assertSame(0, $this->connection->fetchOne("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()"));
    }

    /** @param list<array{equal: list<string>, sort?: string}> $lookups */
    private function change(array $lookups, ?Connection $connection = null, int $seconds = 5, ?LookupIndexes $indexes = null): void
    {
        $connection ??= $this->connection;
        $types = new DbalTypeRepository($connection, new TypeDefinitionParser());
        new ChangeLookups(new GetType($types), new TypeDefinitionParser(), new DbalDefinitionLock($connection, $seconds), $types, $indexes ?? new DbalLookupIndexes($connection))(new TypeName('sale'), new SentLookups(self::json($lookups)));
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
