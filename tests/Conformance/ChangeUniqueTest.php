<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Types\Exception\ValuesShared;
use App\Application\Types\Port\TypeIndexes;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\UniqueFields;
use App\Infrastructure\Persistence\DbalTypeIndexes;
use App\Infrastructure\Persistence\PresentIndexes;
use App\Infrastructure\Persistence\TypeTableNames;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\TestWith;

final class ChangeUniqueTest extends ObjectsConformanceTestCase
{
    private const array FIELDS = [
        ['name' => 'number', 'kind' => 'text', 'max_length' => 40, 'filterable' => true],
        ['name' => 'unit', 'kind' => 'text', 'max_length' => 20, 'filterable' => true],
        ['name' => 'file_number', 'kind' => 'integer', 'filterable' => true],
    ];

    public function testATypeWithObjectsGetsUniqueFieldsAndLosesThem(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);
        $this->store(1, '{"number":"A-1","unit":"north"}');
        $this->store(2, '{"number":"A-2","unit":"north"}');
        $this->store(3, '{"unit":"north"}');
        $this->store(4, '{"unit":"north"}');
        $states = [];

        foreach ([[['number']], [['number']], [['unit', 'number']], [['number'], ['unit', 'number']], []] as $unique) {
            // WHEN
            $version = $this->change($unique);

            // THEN
            $states[] = [$version, $this->unique(), $this->isTaken('{"number":"A-1","unit":"north"}')];
        }

        self::assertSame([
            ['1.1', ['number'], true], ['1.1', ['number'], true], ['1.2', ['unit,number'], true], ['1.3', ['number', 'unit,number'], true], ['1.4', [], false],
        ], $states);
    }

    public function testObjectsThatShareAValueAreNamedAndNothingIsChanged(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);

        foreach (range(1, 12) as $number) {
            $this->store($number, '{"number":"same"}');
        }

        foreach (range(20, 40) as $number) {
            $this->store($number, \sprintf('{"number":"%d","unit":"north"}', intdiv($number, 2)));
        }

        $before = $this->tables('contract');
        $fields = [...self::FIELDS, ['name' => 'new', 'kind' => 'integer', 'filterable' => true]];

        // WHEN
        $shared = $this->shared([['new'], ['file_number'], ['unit', 'number'], ['number']], $fields);

        // THEN
        self::assertSame([[2, 2, [20, 21]], [2, 2, [22, 23]], [2, 2, [24, 25]], [2, 2, [26, 27]], [2, 2, [28, 29]], [2, 2, [30, 31]], [2, 2, [32, 33]], [2, 2, [34, 35]], [2, 2, [36, 37]], [2, 2, [38, 39]]], $shared);
        self::assertSame([[0, 12, range(1, 10)], [0, 2, [20, 21]]], \array_slice($this->shared([['number']]), 0, 2));
        self::assertSame([$before, '1.0'], [$this->tables('contract'), $this->type('contract')->version->toString()]);
    }

    /** They are words that the search for shared values needs itself. */
    public function testFieldsOfAnyNameCanBeUnique(): void
    {
        // GIVEN
        $names = ['one', 'other', 'objects', 'g', 'd', 'g0', 'o0', 's'];
        $fields = array_map(static fn(string $name): array => ['name' => $name, 'kind' => 'integer', 'filterable' => true], $names);
        $this->define('contract', $fields);
        $this->store(1, '{"one":1,"other":2,"objects":3,"g":4,"d":5,"g0":6,"o0":7,"s":8}');
        $this->store(2, '{"one":1,"other":2,"objects":3,"g":4,"d":5,"g0":6,"o0":7,"s":8}');
        $unique = array_map(static fn(string $name): array => [$name], $names);

        // WHEN
        $shared = $this->shared($unique, $fields);
        $this->delete($this->connection, 'contract', 2);
        $version = $this->change($unique, $fields);

        // THEN
        self::assertSame([array_map(static fn(int $rule): array => [$rule, 2, [1, 2]], range(0, 7)), '1.1'], [$shared, $version]);
    }

    /**
     * @param list<array<string, mixed>> $longer
     * @param list<list<string>> $was
     */
    #[TestWith([[['name' => 'a', 'kind' => 'text', 'max_length' => 255, 'filterable' => true], ['name' => 'b', 'kind' => 'text', 'max_length' => 255, 'filterable' => true], ['name' => 'c', 'kind' => 'text', 'max_length' => 255, 'filterable' => true]], [['a', 'b', 'c']]])]
    #[TestWith([[['name' => 'a', 'kind' => 'text', 'max_length' => 1000], ['name' => 'b', 'kind' => 'text', 'max_length' => 200, 'filterable' => true], ['name' => 'c', 'kind' => 'text', 'max_length' => 255, 'filterable' => true]], [['a']]])]
    public function testARefusedChangeLeavesTheFormerIndexesAsTheyWere(array $longer, array $was): void
    {
        // GIVEN
        $text = ['kind' => 'text', 'max_length' => 200, 'filterable' => true];
        $number = ['name' => 'd', 'kind' => 'integer', 'filterable' => true];
        $this->define('contract', [['name' => 'a'] + $text, ['name' => 'b'] + $text, ['name' => 'c'] + $text, $number], unique: $was, lookups: [['equal' => ['a', 'b', 'c']]]);
        $this->store(1, '{"a":"a","b":"b","c":"c","d":1}');
        $before = $this->tables('contract');
        $unique = null;

        // WHEN
        $shared = $this->shared([['d']], [...$longer, $number], $this->indexes(before: function () use (&$unique): void {
            // Whoever writes at the same moment is refused by the index alone.
            $unique = $this->unique();
            $this->store(2, '{"a":"other","b":"b","c":"c","d":1}');
        }));

        // THEN
        self::assertSame([array_map(static fn(array $fields): string => implode(',', $fields), $was), [[0, 2, [1, 2]]]], [$unique, $shared]);
        self::assertTrue($this->isTaken('{"a":"a","b":"b","c":"c","d":2}'));
        self::assertSame($before, $this->tables('contract'));
    }

    /** More than MariaDB has on a table, as long as both definitions have theirs. */
    public function testWhatIsUniqueStaysSoWhileManyIndexesAreReplaced(): void
    {
        // GIVEN
        $names = array_map(static fn(int $number): string => 'f' . $number, range(1, 32));
        $fields = array_map(static fn(string $name): array => ['name' => $name, 'kind' => 'integer', 'filterable' => true], $names);
        $unique = static fn(int $from): array => array_map(static fn(string $name): array => [$name, 'f32'], \array_slice($names, $from, 8));
        $lookups = static fn(int $from): array => array_map(static fn(string $name): array => ['equal' => [$name, 'f31', 'f32']], \array_slice($names, $from, 8));
        $this->define('contract', $fields, unique: $unique(0), lookups: $lookups(0));
        $this->store(1, '{"f1":1,"f16":1,"f32":1}');
        $before = $this->tables('contract');
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $missing = [];
        $breaking->beforeEach = function () use (&$missing, $unique): void {
            $missing = [...$missing, ...array_diff(array_map(static fn(array $fields): string => implode(',', $fields), $unique(0)), $this->unique())];
        };

        // WHEN
        try {
            $this->changeType(self::definitionOf('contract', $fields, unique: $unique(8), lookups: $lookups(8)), $breaking, indexes: $this->indexes(before: fn() => $this->write($breaking, 'contract', 2, '{"f16":1,"f32":1}'), connection: $breaking));
            self::fail('It was accepted.');
        } catch (ValuesShared) {
        }

        // THEN
        $breaking->close();
        self::assertSame($before, $this->tables('contract'));
        self::assertSame([], $missing);
    }

    public function testAValueThatComesToBeSharedMeanwhileIsFoundToo(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);
        $this->store(1, '{"number":"A-1","unit":"north"}');

        // WHEN
        $shared = $this->shared([['unit'], ['number']], indexes: $this->indexes(before: fn() => $this->store(2, '{"number":"A-1"}')));

        // THEN
        self::assertSame([[[1, 2, [1, 2]]], []], [$shared, $this->unique()]);
        self::assertSame('1.0', $this->type('contract')->version->toString());

        if (!$this->isSqlite()) {
            self::assertTrue($this->store(3, '{"number":"A-1","unit":"north"}'));
        }
    }

    /** Only PostgreSQL leaves something behind. */
    public function testAnIndexThatWasLeftHalfBuiltIsBuiltAgain(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);
        $this->store(1, '{"number":"A-1"}');
        $this->store(2, '{"number":"A-1"}');

        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $name = TypeTableNames::unique('data_contract_v1', self::firstUnique([['number']]));

            try {
                $this->connection->executeStatement(\sprintf('CREATE UNIQUE INDEX CONCURRENTLY %s ON data_contract_v1 (number)', $name));
                self::fail('Nothing interrupted it.');
            } catch (UniqueConstraintViolationException) {
                self::assertSame([$name => ['number', false]], array_intersect_key(new PresentIndexes($this->connection)->of('data_contract_v1'), [$name => true]));
            }
        }

        $this->store(2, '{"number":"A-2"}');

        // WHEN
        $this->change([['number']]);

        // THEN
        self::assertSame(['number'], $this->unique());
    }

    public function testAValueThatWasSharedForAMomentIsInNobodysWay(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);
        $this->store(1, '{"number":"A-1"}');
        $this->store(2, '{"number":"A-1"}');
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());

        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $statements = 0;
            // The second statement drops what the first one has left half built.
            $breaking->beforeEach = function () use (&$statements): void {
                if (++$statements === 2) {
                    $this->delete($this->connection, 'contract', 2);
                }
            };
        } else {
            try {
                $this->connection->executeStatement('CREATE UNIQUE INDEX uq0_shared ON data_contract_v1 (number)');
                self::fail('The value is not shared.');
            } catch (UniqueConstraintViolationException $exception) {
                $breaking->failure = $exception;
                $breaking->statementsLeft = 0;
            }

            $this->delete($this->connection, 'contract', 2);
        }

        // WHEN
        new DbalTypeIndexes($breaking)->build(self::definitionOf('contract', self::FIELDS, unique: [['number']]), new MajorVersion(1));

        // THEN
        self::assertSame(['number'], $this->unique());
        $breaking->close();
        $this->change([['number']]);
    }

    /** @param list<list<string>> $then what is sent afterwards */
    #[TestWith([[['number']], '1.1', true])]
    #[TestWith([[], '1.0', false])]
    public function testWhoeverWritesAfterAnInterruptedChangeIsToldWhy(array $then, string $version, bool $isTaken): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);
        $this->store(1, '{"number":"A-1"}');
        new DbalTypeIndexes($this->connection)->build(self::definitionOf('contract', self::FIELDS, unique: [['number']]), new MajorVersion(1));

        try {
            // WHEN
            $this->store(2, '{"number":"A-1"}');
            self::fail('The index let it pass.');
        } catch (ValueTaken $refusal) {
            // THEN
            $messages = array_map(static fn($value): string => $value->finding()->pointer->toString() . ' ' . $value->finding()->message, iterator_to_array($refusal->values));
            self::assertSame([\sprintf('/number The object "%s" has the same value in "number". That is refused because of a change of the type that is not finished.', self::id(1))], $messages);
        }

        $this->differences = ['Left index ' . TypeTableNames::unique('data_contract_v1', self::firstUnique([['number']])) . ' of data_contract_v1 (number)'];
        self::assertSame($this->differences, $this->differences());

        // WHEN
        $sent = $this->change($then);

        // THEN
        $this->differences = [];
        self::assertSame([$version, $isTaken], [$sent, $this->isTaken('{"number":"A-1"}')]);
    }

    public function testWhoeverWritesByTheFormerDefinitionMeanwhileIsRefusedHonestly(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);
        $this->store(1, '{"number":"A-1"}');
        $other = $this->otherConnection();
        $answers = [];
        $write = function () use ($other, &$answers): void {
            foreach (['{"number":"A-1"}', '{"number":"A-2"}'] as $number => $json) {
                try {
                    $answers[] = $this->write($other, 'contract', 2 + $number, $json);
                } catch (ValueTaken|WriteInterrupted $refusal) {
                    $answers[] = $refusal::class;
                }
            }
        };

        // WHEN
        $this->change([['number']], indexes: $this->indexes(after: $write));

        // THEN
        self::assertSame($this->isSqlite() ? [WriteInterrupted::class, WriteInterrupted::class] : [ValueTaken::class, true], $answers);
        self::assertTrue($this->isTaken('{"number":"A-1"}'));
        $other->close();
    }

    /**
     * @param list<int> $lengths of the texts afterwards
     * @param list<list<string>> $then
     */
    #[TestWith([[255, 255, 140], [['a', 'b', 'c']]])]
    #[TestWith([[255, 255, 255], [['a', 'b']]])]
    #[TestWith([[255, 255, 255], []])]
    public function testTextsGetLongerTogetherWithWhatIsUnique(array $lengths, array $then): void
    {
        // GIVEN
        $texts = static fn(int ...$lengths): array => array_map(static fn(string $name, int $length): array => ['name' => $name, 'kind' => 'text', 'max_length' => $length, 'filterable' => true], ['a', 'b', 'c'], $lengths);
        // Any others would be compressed.
        mt_srand(1);
        $characters = array_map(static fn(): string => mb_chr(mt_rand(0x10000, 0x10FFFF)), range(1, 255));
        $content = static fn(int ...$lengths): string => json_encode(array_combine(['a', 'b', 'c'], array_map(static fn(int $length, int $from): string => implode('', \array_slice([...\array_slice($characters, $from), ...$characters], 0, $length)), $lengths, [0, 80, 160])), \JSON_THROW_ON_ERROR);
        $this->define('contract', $texts(200, 200, 140), unique: [['a', 'b', 'c'], ['c']]);
        $this->store(1, \sprintf('{"a":"%1$s","b":"%1$s","c":"c"}', str_repeat('a', 200)));

        // WHEN
        $written = false;
        $this->change($then, $texts(...$lengths), $this->indexes(switched: function () use ($content, $lengths, &$written): void {
            $written = $this->store(2, $content(...$lengths));
        }));

        // THEN
        self::assertTrue($written);
        self::assertSame($then !== [], $this->isTaken($content(...$lengths)));
    }

    /**
     * @param list<list<string>> $unique
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array{int, int, list<int>}> of each value the place in the definition, how many share it, and who is named
     */
    private function shared(array $unique, array $fields = self::FIELDS, ?TypeIndexes $indexes = null): array
    {
        try {
            $this->change($unique, $fields, $indexes);
        } catch (ValuesShared $refusal) {
            self::assertNull($refusal->getPrevious());
            $shared = [];

            foreach ($refusal->values as $value) {
                $shared[] = [$value->rule, $value->objects, array_map(static fn($id): int => (int) substr($id->value, -12), iterator_to_array($value->named, false))];
            }

            return $shared;
        }

        self::fail('The change was accepted.');
    }

    /**
     * @param list<list<string>> $unique
     * @param list<array<string, mixed>> $fields
     */
    private function change(array $unique, array $fields = self::FIELDS, ?TypeIndexes $indexes = null): string
    {
        return $this->changeType(self::definitionOf('contract', $fields, unique: $unique), indexes: $indexes)->version->toString();
    }

    private function store(int $number, string $json): bool
    {
        return $this->write($this->connection, 'contract', $number, $json);
    }

    private function isTaken(string $json): bool
    {
        try {
            $this->store(99, $json);
            $this->delete($this->connection, 'contract', 99);

            return false;
        } catch (ValueTaken) {
            return true;
        }
    }

    private function isSqlite(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
    }

    /** @return list<string> the columns of each index that refuses values */
    private function unique(): array
    {
        $unique = [];

        foreach ($this->connection->createSchemaManager()->introspectTable('data_contract_v1')->getIndexes() as $index) {
            if ($index->isUnique() && !$index->isPrimary()) {
                $unique[] = implode(',', $index->getUnquotedColumns());
            }
        }

        sort($unique);

        return $unique;
    }

    /** @param list<list<string>> $unique */
    private static function firstUnique(array $unique): UniqueFields
    {
        return array_first(iterator_to_array(self::definitionOf('contract', self::FIELDS, unique: $unique)->unique)) ?? self::fail('Nothing is unique.');
    }

    /**
     * @param (\Closure(): mixed)|null $before what happens when the values were looked through
     * @param (\Closure(): mixed)|null $after what happens when the indexes are there, and the definition is still the former one
     * @param (\Closure(): mixed)|null $switched what happens before the former indexes go
     */
    private function indexes(?\Closure $before = null, ?\Closure $after = null, ?\Closure $switched = null, ?Connection $connection = null): TypeIndexes
    {
        return new readonly class (new DbalTypeIndexes($connection ?? $this->connection), $before, $after, $switched) implements TypeIndexes {
            public function __construct(private TypeIndexes $indexes, private ?\Closure $before, private ?\Closure $after, private ?\Closure $switched) {}

            public function refuseSharedValues(TypeDefinition $definition, MajorVersion $major): void
            {
                $this->indexes->refuseSharedValues($definition, $major);
            }

            public function build(TypeDefinition $definition, MajorVersion $major): void
            {
                if ($this->before !== null) {
                    ($this->before)();
                }

                $this->indexes->build($definition, $major);

                if ($this->after !== null) {
                    ($this->after)();
                }
            }

            public function dropOthers(TypeDefinition $definition, MajorVersion $major): void
            {
                if ($this->switched !== null) {
                    ($this->switched)();
                }

                $this->indexes->dropOthers($definition, $major);
            }
        };
    }
}
