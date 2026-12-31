<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\AuditEntry;
use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\PageSize;
use App\Application\Types\ChangeLookups;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\GetType;
use App\Application\Types\Port\TypeIndexes;
use App\Application\Types\SentLookups;
use App\Application\Types\TypeGrowth;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\TypeNeedsMigration;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use App\Infrastructure\Persistence\DbalAuditReader;
use App\Infrastructure\Persistence\DbalChangeReader;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalGrowingTables;
use App\Infrastructure\Persistence\DbalReferrerReader;
use App\Infrastructure\Persistence\DbalRevisionReader;
use App\Infrastructure\Persistence\DbalTypeIndexes;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalTypeTables;
use App\Infrastructure\Persistence\TypeGate;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class ChangeTypeTest extends ObjectsConformanceTestCase
{
    private const array CITY = ['name' => 'city', 'kind' => 'text', 'max_length' => 10, 'filterable' => true];

    private const array NAME = ['name' => 'name', 'kind' => 'text', 'max_length' => 20];

    /**
     * @param list<array<string, mixed>> $former
     * @param list<array<string, mixed>> $new
     * @param string $before what was written before
     * @param string $after what only the new definition allows
     */
    #[DataProvider('changes')]
    public function testATypeThatWasChangedIsLikeOneThatIsNew(array $former, array $new, string $before, string $after): void
    {
        // GIVEN
        $this->define('unit', [self::NAME]);
        $this->write($this->connection, 'unit', 99, '{}');
        $this->define('contract', $former);
        $this->define('book', $new);
        $before = self::json($before);
        $after = self::json($after);
        $this->write($this->connection, 'contract', 1, $before);

        // WHEN
        $type = $this->changeType(self::definitionOf('contract', $new));

        // THEN
        self::assertSame('1.1', $type->version->toString());
        self::assertSame($this->tables('book'), $this->tables('contract'));
        self::assertSame($before, $this->content('contract', 1));
        self::assertTrue($this->write($this->connection, 'contract', 2, $after));
        self::assertFalse($this->write($this->connection, 'contract', 1, $after));
        self::assertSame([$after, $after], [$this->content('contract', 1), $this->content('contract', 2)]);
        self::assertSame(2, $this->delete($this->connection, 'contract', 2));
        self::assertSame(1, $this->rows('data_contract_v1'));
    }

    /** @return iterable<string, array{list<array<string, mixed>>, list<array<string, mixed>>, string, string}> */
    public static function changes(): iterable
    {
        $text = ['name' => 'a', 'kind' => 'text'];
        $filterable = ['filterable' => true, 'max_length' => 60] + $text;
        $long = static fn(int $length): string => \sprintf('{"a":"%s"}', str_repeat('ż', $length));

        yield 'a field of every kind' => [[$text], [
            ['name' => 'order', 'kind' => 'text', 'max_length' => 20, 'filterable' => true],
            $text,
            ['name' => 'c', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'd', 'kind' => 'decimal', 'precision' => 5, 'scale' => 2, 'filterable' => true],
            ['name' => 'e', 'kind' => 'date', 'filterable' => true],
            ['name' => 'f', 'kind' => 'datetime'],
            ['name' => 'g', 'kind' => 'boolean', 'filterable' => true],
            ['name' => 'h', 'kind' => 'choice', 'options' => ['x'], 'filterable' => true],
            ['name' => 'i', 'kind' => 'reference', 'to' => 'unit'],
            ['name' => 'j', 'kind' => 'file'],
            ['name' => 'k', 'kind' => 'external_address'],
        ], '{"a":"x"}', '{"order":"y","a":"x","c":3,"d":1.5,"e":"2026-12-31","f":"2026-12-31T10:00:00Z","g":true,"h":"x","i":"99","k":"https://example.com/a"}'];
        yield 'a structure' => [[$text], [$text, ['name' => 'place', 'kind' => 'structure', 'fields' => [self::CITY]]], '{"a":"x"}', '{"a":"x","place":{"city":"Lublin"}}'];
        yield 'lists' => [[$text], [$text, ['name' => 'numbers', 'kind' => 'list', 'of' => ['kind' => 'integer', 'filterable' => true]], ['name' => 'places', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::described(self::CITY)]]]], '{"a":"x"}', '{"a":"x","numbers":[3,1],"places":[{"city":"Lublin"}]}'];
        yield 'fields inside' => [
            [['name' => 'place', 'kind' => 'structure', 'fields' => [self::CITY]], ['name' => 'places', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::described(self::CITY)]]]],
            [
                ['name' => 'place', 'kind' => 'structure', 'fields' => [self::CITY, ['name' => 'zip', 'kind' => 'integer', 'filterable' => true]]],
                ['name' => 'places', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::described(self::CITY), self::described(['name' => 'unit', 'kind' => 'reference', 'to' => 'unit'])]]],
            ],
            '{"place":{"city":"Lublin"},"places":[{"city":"Lublin"},{"city":"Kielce"}]}',
            '{"place":{"city":"Lublin","zip":20},"places":[{"city":"Lublin","unit":"99"}]}',
        ];
        yield 'a longer text' => [[['max_length' => 60] + $text], [['max_length' => 5000] + $text], $long(60), $long(5000)];
        yield 'a longer text that is filtered by' => [[$filterable], [['max_length' => 200] + $filterable], $long(60), $long(200)];
        yield 'a text to filter by' => [[['max_length' => 60] + $text], [['max_length' => 200] + $filterable], $long(60), $long(200)];
        yield 'a text not to filter by any more' => [[$filterable], [$text], $long(60), $long(5000)];
        yield 'numbers to filter by' => [[['name' => 'a', 'kind' => 'integer', 'filterable' => true], ['name' => 'b', 'kind' => 'integer'], ['name' => 'c', 'kind' => 'integer', 'filterable' => true, 'min' => 3]], [['name' => 'a', 'kind' => 'integer'], ['name' => 'b', 'kind' => 'integer', 'filterable' => true], ['name' => 'c', 'kind' => 'integer', 'filterable' => true, 'min' => 2]], '{"a":1,"b":2,"c":3}', '{"a":1,"b":2,"c":2}'];
        yield 'more options' => [[['name' => 'a', 'kind' => 'choice', 'options' => ['x'], 'filterable' => true]], [['name' => 'a', 'kind' => 'choice', 'options' => ['y', 'x'], 'filterable' => true]], '{"a":"x"}', '{"a":"y"}'];
        yield 'not required any more' => [
            [
                ['name' => 'a', 'kind' => 'text', 'max_length' => 20, 'required' => true, 'filterable' => true],
                ['name' => 'b', 'kind' => 'reference', 'to' => 'unit', 'required' => true],
                ['name' => 'c', 'kind' => 'integer', 'required' => true],
                ['name' => 'place', 'kind' => 'structure', 'required' => true, 'fields' => [['required' => true] + self::CITY]],
                ['name' => 'places', 'kind' => 'list', 'required' => true, 'of' => ['kind' => 'structure', 'fields' => [self::described(['required' => true] + self::CITY), self::described(['name' => 'zip', 'kind' => 'integer'])]]],
            ],
            [
                ['name' => 'a', 'kind' => 'text', 'max_length' => 90, 'filterable' => true],
                ['name' => 'b', 'kind' => 'reference', 'to' => 'unit'],
                ['name' => 'c', 'kind' => 'integer'],
                ['name' => 'place', 'kind' => 'structure', 'fields' => [['required' => true] + self::CITY]],
                ['name' => 'places', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::described(self::CITY), self::described(['name' => 'zip', 'kind' => 'integer'])]]],
            ],
            '{"a":"x","b":"99","c":1,"place":{"city":"Lublin"},"places":[{"city":"Lublin"}]}',
            '{"places":[{"zip":3}]}',
        ];
    }

    public function testTwoFieldsOfOneLookupAreChangedAtOnce(): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'text', 'max_length' => 60, 'filterable' => true];
        $b = ['name' => 'b'] + $a;
        $lookup = [['equal' => ['a', 'b']]];
        $required = ['required' => true];
        $this->define('contract', [$required + $a, $required + $b], lookups: $lookup);
        $this->write($this->connection, 'contract', 1, '{"a":"x","b":"y"}');

        // WHEN
        $this->changeType(self::definitionOf('contract', [$a, $b], lookups: $lookup));

        // THEN
        self::assertContains('a,b,id', $this->tables('contract')['data_v1'][1]);

        // WHEN
        $long = ['filterable' => false, 'max_length' => 5000];
        $this->changeType(self::definitionOf('contract', [$long + $a, $long + $b]));

        // THEN
        self::assertSame(['id'], $this->tables('contract')['data_v1'][1]);
        self::assertSame('{"a":"x","b":"y"}', $this->content('contract', 1));
    }

    #[DataProvider('ways')]
    public function testATextThatOutgrowsItsIndexIsNeverRefused(bool $back): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'text', 'max_length' => 60, 'filterable' => true];
        $b = ['name' => 'b'] + $a;
        $former = self::definitionOf('contract', [$a, $b]);
        $new = self::definitionOf('contract', [['filterable' => false, 'max_length' => 100_000] + $a, $b, ['name' => 'c'] + $a, ['name' => 'd'] + $a], lookups: [['equal' => ['c', 'd']]]);
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        // A text that repeats itself would be compressed.
        mt_srand(1);
        $long = implode('', array_map(static fn(): string => \sprintf('%08x', mt_rand()), range(1, 5000)));

        for ($statements = 0, $finished = false; !$finished; ++$statements) {
            $this->define('contract', [$a, $b]);
            $this->write($this->connection, 'contract', 1, '{"a":"x"}');
            $breaking->statementsLeft = $statements;

            try {
                $this->changeType($new, $breaking);
                $finished = true;
            } catch (\RuntimeException) {
            }

            $breaking->close();
            $breaking->statementsLeft = null;

            if ($this->type('contract')->version->toString() === '1.1') {
                // THEN
                self::assertTrue($this->write($this->connection, 'contract', 2, \sprintf('{"a":"%s"}', $long)));
            } elseif ($back) {
                // WHEN
                $this->changeType($former);

                // THEN
                self::assertSame(['a,id', 'b,id', 'id'], $this->tables('contract')['data_v1'][1], \sprintf('After %d statements.', $statements));
            } else {
                // WHEN
                $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
                new ChangeLookups(new GetType($types), new TypeDefinitionParser(), new DbalDefinitionLock($this->connection), $types, new DbalGrowingTables($this->connection), new DbalTypeIndexes($this->connection))(new TypeName('contract'), new SentLookups('{"lookups":[{"equal":["a","b"]}]}'));

                // THEN
                self::assertSame(['a,b,id', 'a,id', 'b,id', 'id'], $this->tables('contract')['data_v1'][1], \sprintf('After %d statements.', $statements));
            }

            $this->changeType($new);
            $this->forget('contract');
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function ways(): iterable
    {
        yield 'the former definition is sent again' => [true];
        yield 'other lookups are sent' => [false];
    }

    /** What was there before goes on as if it had been written after the change. */
    /**
     * @param array<string, mixed> $changed
     * @param bool $isLeft whether the lookup is only one that an interrupted change left
     */
    #[TestWith([['max_length' => 255], false])]
    #[TestWith([['max_length' => 255, 'filterable' => false], false])]
    #[TestWith([['max_length' => 255], true])]
    public function testTextsThatOutgrowTheirLookupTogetherAreNeverRefused(array $changed, bool $isLeft): void
    {
        // GIVEN
        $lookup = [['equal' => ['a', 'b', 'c']]];
        $this->define('contract', self::threeTexts([]), lookups: $isLeft ? [] : $lookup);

        if ($isLeft) {
            new DbalTypeIndexes($this->connection)->build(self::definitionOf('contract', self::threeTexts([]), lookups: $lookup), new MajorVersion(1));
        }

        // Any others would be compressed.
        mt_srand(1);
        $longest = static fn(): string => implode('', array_map(static fn(): string => mb_chr(mt_rand(0x10000, 0x10FFFF)), range(1, 255)));
        $written = false;
        $indexes = new readonly class (new DbalTypeIndexes($this->connection), function () use ($longest, &$written): void {
            $written = $this->write($this->connection, 'contract', 1, json_encode(['a' => $longest(), 'b' => $longest(), 'c' => $longest()], \JSON_THROW_ON_ERROR));
        }) implements TypeIndexes {
            public function __construct(private TypeIndexes $indexes, private \Closure $first) {}

            public function build(TypeDefinition $definition, MajorVersion $major): void
            {
                $this->indexes->build($definition, $major);
            }

            public function dropOthers(TypeDefinition $definition, MajorVersion $major): void
            {
                ($this->first)();
                $this->indexes->dropOthers($definition, $major);
            }
        };

        // WHEN
        $this->changeType(self::definitionOf('contract', self::threeTexts($changed)), indexes: $indexes);

        // THEN
        self::assertTrue($written);
        self::assertNotContains('a,b,c,id', $this->tables('contract')['data_v1'][1]);
    }

    public function testALookupFitsAfterAWideningThatWasInterrupted(): void
    {
        // GIVEN
        $former = self::definitionOf('contract', self::threeTexts(['max_length' => 200]));
        $this->define('contract', self::threeTexts(['max_length' => 200]));
        new DbalGrowingTables($this->connection)->prepare(new TypeGrowth($former, self::definitionOf('contract', self::threeTexts(['max_length' => 255])), new MajorVersion(1), null));
        $longest = str_repeat("\u{1F4C4}", 200);
        $this->write($this->connection, 'contract', 1, \sprintf('{"a":"%1$s","b":"%1$s","c":"%1$s"}', $longest));
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());

        // WHEN
        new ChangeLookups(new GetType($types), new TypeDefinitionParser(), new DbalDefinitionLock($this->connection), $types, new DbalGrowingTables($this->connection), new DbalTypeIndexes($this->connection))(
            new TypeName('contract'),
            new SentLookups('{"lookups":[{"equal":["a","b","c"]}]}'),
        );

        // THEN
        self::assertContains('a,b,c,id', $this->tables('contract')['data_v1'][1]);
        self::assertStringContainsString(\sprintf('"c":"%s"', $longest), (string) $this->content('contract', 1));
    }

    /** What the first one left wider is in the way of the second, whatever the order of the fields. */
    public function testAnotherChangeFollowsOneThatWasInterrupted(): void
    {
        // GIVEN
        $lookup = [['equal' => ['a', 'b', 'c']]];
        $fields = static fn(int ...$lengths): array => array_map(static fn(array $field, int $length): array => ['max_length' => $length] + $field, self::threeTexts([]), array_values($lengths));
        $former = self::definitionOf('contract', $fields(100, 100, 100), lookups: $lookup);
        $this->define('contract', $fields(100, 100, 100), lookups: $lookup);
        new DbalGrowingTables($this->connection)->prepare(new TypeGrowth($former, self::definitionOf('contract', $fields(100, 255, 255), lookups: $lookup), new MajorVersion(1), null));

        // WHEN
        $this->changeType(self::definitionOf('contract', $fields(255, 255, 100), lookups: $lookup));

        // THEN
        self::assertContains('a,b,c,id', $this->tables('contract')['data_v1'][1]);
        $this->write($this->connection, 'contract', 1, \sprintf('{"a":"%1$s","b":"%1$s"}', str_repeat("\u{1F4C4}", 255)));
    }

    public function testColumnsOfEveryKindAreChangedTogether(): void
    {
        // GIVEN
        $text = static fn(string $name, int $length, bool $filterable, bool $required = false): array => ['name' => $name, 'kind' => 'text', 'max_length' => $length, 'filterable' => $filterable, 'required' => $required];
        $this->define('contract', [$text('longer', 60, true), $text('outgrown', 200, true), $text('found', 200, false), $text('optional', 60, true, true), ['name' => 'number', 'kind' => 'integer', 'required' => true]]);
        $object = '{"longer":"a","outgrown":"b","found":"c","optional":"d","number":1}';
        $this->write($this->connection, 'contract', 1, $object);

        // WHEN
        $this->changeType(self::definitionOf('contract', [$text('longer', 200, true), $text('outgrown', 5000, false), $text('found', 200, true), $text('optional', 60, true), ['name' => 'number', 'kind' => 'integer'], $text('new', 9, true)]));

        // THEN
        self::assertSame(['found,id', 'id', 'longer,id', 'new,id', 'optional,id'], $this->tables('contract')['data_v1'][1]);
        self::assertSame($object, $this->content('contract', 1));
        $this->write($this->connection, 'contract', 2, \sprintf('{"longer":"%s","outgrown":"%s"}', str_repeat('x', 200), str_repeat('x', 5000)));
    }

    public function testEverythingWorksAcrossAChange(): void
    {
        // GIVEN
        $former = [['name' => 'size', 'kind' => 'integer', 'filterable' => true], ['name' => 'title', 'kind' => 'text', 'max_length' => 5]];
        $first = $this->define('contract', $former, versioned: true, audited: true);

        foreach ([1, 2, 3] as $number) {
            $this->write($this->connection, 'contract', $number, \sprintf('{"size":%d,"title":"old"}', $number));
        }

        $page = $this->listObjects()(new TypeName('contract'), new ListParameters('', '', 'size', '', new PageSize(2)));
        $new = [$former[0], ['max_length' => 50, 'filterable' => true] + $former[1], ['name' => 'note', 'kind' => 'text', 'max_length' => 20, 'filterable' => true], ['name' => 'place', 'kind' => 'structure', 'fields' => [self::CITY]], ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'integer', 'filterable' => true]]];

        // WHEN
        $type = $this->changeType(self::definitionOf('contract', $new, versioned: true, audited: true));

        // THEN
        self::assertSame([3], $this->numbers(new ListParameters('', '', 'size', $page->next ?? '', new PageSize(2))));
        self::assertSame([1, 2, 3], $this->numbers(self::filter("note == null and place.city == null and title == 'old'")));

        // WHEN
        $this->write($this->connection, 'contract', 1, '{"size":1,"title":"longer than before","note":"x","place":{"city":"Lublin"},"tags":[7]}');

        // THEN
        self::assertSame([1], $this->numbers(self::filter("note == 'x' and place.city == 'Lublin'")));
        self::assertSame([1, 3, 2], $this->numbers(new ListParameters('', '', '-note', '', new PageSize(10))));
        $revisions = new DbalRevisionReader($this->connection, new DbalTypeRepository($this->connection, new TypeDefinitionParser()));
        $shown = static fn(int $number): ?string => $revisions->find($type, new ObjectId(self::id(1)), new RevisionNumber($number))?->content?->toJson();
        self::assertSame(['{"size":1,"title":"old"}', '{"size":1,"title":"longer than before","note":"x","place":{"city":"Lublin"},"tags":[7]}'], [$shown(1), $shown(2)]);
        self::assertSame([[1, 0], [1, 1]], $this->connection->fetchAllNumeric('SELECT type_major, type_minor FROM data_contract_revisions WHERE object_id = ? ORDER BY rev', [self::id(1)]));

        // WHEN
        $restored = $this->restore('contract', 1, 1, 'jan', '13:00:00');
        $deleted = $this->delete($this->connection, 'contract', 2);
        $back = $this->restore('contract', 2, 1, 'jan', '13:30:00');

        // THEN
        self::assertSame([3, 2, 3], [$restored, $deleted, $back]);
        self::assertSame(['{"size":1,"title":"old"}', '{"size":2,"title":"old"}'], [$this->content('contract', 1), $this->content('contract', 2)]);
        self::assertCount(7, new DbalChangeReader($this->connection)->list($type, new PageSize(100), null));
        $audited = new DbalAuditReader($this->connection)->list($type, new ObjectId(self::id(1)), new PageSize(100), null);
        self::assertSame([4, 4, 2], array_values(array_map(static fn(AuditEntry $entry): int => iterator_count($entry->fields), iterator_to_array($audited))));
        self::assertTrue(new DbalTypeRepository($this->connection, new TypeDefinitionParser())->definitionIn($type, TypeVersion::first())->equals($first->definition));
        self::assertSame(['active', 'former'], $this->connection->fetchFirstColumn('SELECT state FROM type_versions v JOIN types t ON t.id = v.type_id WHERE t.name = ? ORDER BY state', ['contract']));
    }

    public function testWhatWasInterruptedAtAnyStatementIsFinishedByRepeatingIt(): void
    {
        // GIVEN
        [$former, $new] = self::aLotToDo();
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $this->define('unit', [self::NAME]);
        $this->write($this->connection, 'unit', 99, '{}');
        $this->define('book', $new);
        $versions = [];

        // Statement by statement, until nothing is left to be interrupted.
        for ($statements = 0; !\in_array('finished', $versions, true); ++$statements) {
            $this->define('contract', $former);
            $this->write($this->connection, 'contract', 1, self::json('{"a":"x","b":"99"}'));

            // WHEN
            $breaking->statementsLeft = $statements;

            try {
                $this->changeType(self::definitionOf('contract', $new), $breaking);
                $finished = true;
            } catch (\RuntimeException $exception) {
                self::assertSame('Interrupted.', $exception->getMessage());
                $finished = false;
            }

            $breaking->close();
            $breaking->statementsLeft = null;
            $versions[] = $finished ? 'finished' : $this->type('contract')->version->toString();
            // Those who know one of the definitions go on.
            self::assertTrue($this->write($this->connection, 'contract', 2, self::json('{"a":"y","b":"99"}')));
            self::assertSame(2, $this->delete($this->connection, 'contract', 1));
            $this->write($this->connection, 'contract', 3, self::json('{"a":"z","b":"99"}'));
            self::assertSame([2, 3], $this->numbers(self::filter("a >= 'x'")));
            $this->changeType(self::definitionOf('contract', $new));

            // THEN
            self::assertSame('1.1', $this->type('contract')->version->toString());
            self::assertSame($this->tables('book'), $this->tables('contract'), \sprintf('After %d statements.', $statements));
            self::assertSame([2, 2], [$this->rows('data_contract_v1'), $this->rows('data_contract_v1_place')]);
            self::assertSame([self::json('{"a":"y","b":"99"}'), self::json('{"a":"z","b":"99"}')], [$this->content('contract', 2), $this->content('contract', 3)]);
            $this->forget('contract');
        }

        // SQLite does all of it in one transaction.
        self::assertSame($this->isSqlite() ? ['1.0', 'finished'] : ['1.0', '1.1', 'finished'], array_values(array_unique($versions)));
        self::assertGreaterThan(20, \count($versions));
    }

    public function testAnotherChangeRemovesWhatAnInterruptedOneLeft(): void
    {
        // GIVEN
        [$former, $new] = self::aLotToDo();
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $this->define('unit', [self::NAME]);
        $this->write($this->connection, 'unit', 99, '{}');
        $other = [...$former, ['name' => 'place', 'kind' => 'integer'], ['name' => 'c', 'kind' => 'boolean', 'filterable' => true]];
        $this->define('book', $other);

        for ($statements = 1; $statements < 40; $statements += 3) {
            $this->define('contract', $former);
            $this->write($this->connection, 'contract', 1, self::json('{"a":"x","b":"99"}'));
            $breaking->statementsLeft = $statements;

            try {
                $this->changeType(self::definitionOf('contract', $new), $breaking);
            } catch (\RuntimeException) {
            }

            $breaking->close();
            $breaking->statementsLeft = null;

            // WHEN
            if ($this->type('contract')->version->toString() === '1.0') {
                $this->changeType(self::definitionOf('contract', $other));

                // THEN
                self::assertSame(array_map(array_keys(...), $this->names('book')), array_map(array_keys(...), $this->names('contract')), \sprintf('After %d statements.', $statements));
                self::assertFalse($this->write($this->connection, 'contract', 1, self::json('{"a":"x","b":"99","place":3,"c":true}')));
            }

            $this->forget('contract');
        }
    }

    public function testObjectsAreWrittenAndDeletedBesideEveryStep(): void
    {
        // GIVEN
        [$former, $new] = self::aLotToDo();
        $this->define('unit', [self::NAME]);
        $this->write($this->connection, 'unit', 99, '{}');
        $this->define('contract', $former);
        $this->write($this->connection, 'contract', 1, self::json('{"a":"x","b":"99"}'));
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $other = $this->otherConnection();
        $number = $steps = 1;
        $breaking->beforeEach = function () use ($other, &$number, &$steps): void {
            ++$steps;
            $this->write($other, 'contract', ++$number, self::json('{"a":"x","b":"99"}'));
            // The one before may have a row in a table that whoever deletes it does not know.
            self::assertSame(2, $this->delete($other, 'contract', $number - 1));
        };

        // WHEN
        $this->changeType(self::definitionOf('contract', $new), $breaking);

        // THEN
        self::assertSame([1, 1], [$this->rows('data_contract_v1'), $this->rows('data_contract_v1_place')]);
        self::assertSame(self::json('{"a":"x","b":"99"}'), $this->content('contract', $number));
        self::assertSame([$number], $this->numbers(self::filter('place.city == null')));
        self::assertSame(!$this->isSqlite(), $steps > 10);
        $breaking->close();
        $other->close();
    }

    public function testTwoAtOnceDoNotMix(): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'integer'];
        $this->define('contract', [$a]);
        $other = $this->otherConnection();
        $refused = null;

        // WHEN
        new DbalDefinitionLock($this->connection)->holdForLong(function () use ($other, $a, &$refused): void {
            try {
                $this->changeType(self::definitionOf('contract', [$a, ['name' => 'b', 'kind' => 'integer']]), $other, 0);
            } catch (DefinitionLockTaken $exception) {
                $refused = $exception::class;
            }
        });

        // THEN
        self::assertSame([DefinitionLockTaken::class, '1.0'], [$refused, $this->type('contract')->version->toString()]);
        self::assertSame('1.1', $this->changeType(self::definitionOf('contract', [$a, ['name' => 'b', 'kind' => 'integer']]), $other, 0)->version->toString());
        $other->close();
    }

    /** SQLite lets one transaction write, and its readers see the file as it was. */
    public function testWhoReadsForLongHoldsNobodyUp(): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'integer'];
        $this->define('contract', [$a]);
        $this->write($this->connection, 'contract', 1, '{"a":1}');
        $long = $this->otherConnection();
        $long->beginTransaction();
        $long->fetchAllAssociative('SELECT * FROM data_contract_v1');
        $new = self::definitionOf('contract', [$a, ['name' => 'b', 'kind' => 'integer']]);

        // WHEN
        try {
            $this->changeType($new, seconds: 1);
            $refused = false;
        } catch (DefinitionLockTaken) {
            $refused = true;
        }

        // THEN
        self::assertSame(!$this->isSqlite(), $refused);
        self::assertSame($refused ? '1.0' : '1.1', $this->type('contract')->version->toString());
        self::assertTrue($this->write($this->connection, 'contract', 2, '{"a":2}'));
        $long->rollBack();
        self::assertSame('1.1', $this->changeType($new)->version->toString());
        $long->close();
    }

    public function testATypeIsNotSwitchedWhileSomebodyWritesItsObjects(): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'integer'];
        $this->define('contract', [$a]);
        $new = self::definitionOf('contract', [$a, ['name' => 'place', 'kind' => 'structure', 'fields' => [self::NAME]]]);
        $other = $this->otherConnection();
        $refused = null;

        // WHEN
        $this->write($this->connection, 'contract', 1, '{"a":1}', meanwhile: function () use ($new, $other, &$refused): void {
            try {
                $this->changeType($new, $other, 1);
            } catch (DefinitionLockTaken $exception) {
                $refused = $exception::class;
            }
        });

        // THEN
        self::assertSame([DefinitionLockTaken::class, '1.0'], [$refused, $this->type('contract')->version->toString()]);
        $this->changeType($new, $other);
        self::assertSame(1, $this->rows('data_contract_v1_place'));
        $other->close();
    }

    public function testWhoeverComesAfterTheSwitchWaitsForIt(): void
    {
        // GIVEN
        $this->define('contract', [['name' => 'a', 'kind' => 'integer']]);
        $this->define('book', [['name' => 'a', 'kind' => 'integer']]);
        $other = $this->otherConnection();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('UPDATE types SET id = id WHERE 1 = 0');
        new TypeGate($this->connection)->close(new TypeName('contract'));
        $written = [];

        // WHEN
        foreach (['contract', 'book'] as $type) {
            try {
                $written[] = $this->write($other, $type, 1, '{"a":1}');
            } catch (WriteInterrupted) {
                $written[] = false;
            }
        }

        $this->connection->rollBack();

        // THEN
        self::assertSame([false, !$this->isSqlite()], $written);
        self::assertTrue($this->write($other, 'contract', 1, '{"a":1}'));
        $other->close();
    }

    public function testAnObjectThatANewFieldPointsAtIsKept(): void
    {
        // GIVEN
        $this->define('unit', [self::NAME]);
        $this->write($this->connection, 'unit', 99, '{}');
        $a = ['name' => 'a', 'kind' => 'integer'];
        $this->define('contract', [$a]);
        $this->write($this->connection, 'contract', 1, '{"a":1}');

        // WHEN
        $this->changeType(self::definitionOf('contract', [$a, ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit']]));
        $this->write($this->connection, 'contract', 1, self::json('{"a":1,"unit":"99"}'));

        // THEN
        self::assertCount(1, new DbalReferrerReader($this->connection, new DbalTypeRepository($this->connection, new TypeDefinitionParser()))->fields(new TypeName('unit')));
        $this->expectException(ObjectReferenced::class);
        $this->delete($this->connection, 'unit', 99);
    }

    public function testATypeCanPointAtItselfAndAtOneThatPointsBack(): void
    {
        // GIVEN
        $this->define('unit', [self::NAME]);
        $this->define('contract', [['name' => 'unit', 'kind' => 'reference', 'to' => 'unit']]);

        // WHEN
        $this->changeType(self::definitionOf('unit', [self::NAME, ['name' => 'above', 'kind' => 'reference', 'to' => 'unit'], ['name' => 'contract', 'kind' => 'reference', 'to' => 'contract']]));
        $this->write($this->connection, 'unit', 1, '{}');
        $this->write($this->connection, 'contract', 2, self::json('{"unit":"1"}'));
        $this->write($this->connection, 'unit', 3, self::json('{"above":"1","contract":"2"}'));

        // THEN
        self::assertSame(self::json('{"above":"1","contract":"2"}'), $this->content('unit', 3));
    }

    public function testWhoStillKnowsTheFormerDefinitionIsAskedToReadAgain(): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'text', 'max_length' => 5];
        $former = $this->define('contract', [$a]);
        $this->changeType(self::definitionOf('contract', [['max_length' => 10] + $a]));
        $this->write($this->connection, 'contract', 1, '{"a":"1234567"}');

        // THEN
        $this->expectException(TypeChangedMeanwhile::class);

        // WHEN
        self::repository($this->connection)->find($former, new ObjectId(self::id(1)));
    }

    public function testAReadGoesOnWhenItsTableIsChanged(): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'text', 'max_length' => 70];
        $former = $this->define('contract', [$a]);
        $this->write($this->connection, 'contract', 1, '{"a":"x"}');
        $connection = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());
        // Only for the one it copies the table, and for the other an index would wait for this read.
        $new = $this->isMariaDb() ? ['filterable' => true] + $a : ['max_length' => 500] + $a;
        $tries = 0;

        // WHEN
        $read = self::reader($connection)->snapshot(function (ObjectSnapshot $snapshot) use ($connection, $former, $new, &$tries): ObjectViews {
            $connection->fetchOne('SELECT COUNT(*) FROM types');

            if (++$tries === 1) {
                $this->changeType(self::definitionOf('contract', [$new]));
            }

            return $snapshot->read(ObjectQuery::one($former, new ObjectId(self::id(1))));
        });

        // THEN
        self::assertCount(1, $read);
        // MariaDB cannot show the table as it was.
        self::assertSame($this->isMariaDb() ? 2 : 1, $tries);
        $connection->close();
    }

    public function testNothingIsDoneWhenOneDifferenceNeedsAMigration(): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'integer'];
        $this->define('contract', [$a]);
        $before = $this->tables('contract');

        // WHEN
        try {
            $this->changeType(self::definitionOf('contract', [['required' => true] + $a, ['name' => 'b', 'kind' => 'integer']]));
            self::fail('It was accepted.');
        } catch (TypeNeedsMigration) {
        }

        // THEN
        self::assertSame([$before, '1.0'], [$this->tables('contract'), $this->type('contract')->version->toString()]);
    }

    /** @return array{list<array<string, mixed>>, list<array<string, mixed>>} */
    private static function aLotToDo(): array
    {
        $former = [
            ['name' => 'a', 'kind' => 'text', 'max_length' => 60, 'filterable' => true, 'required' => true],
            ['name' => 'b', 'kind' => 'reference', 'to' => 'unit', 'required' => true],
            ['name' => 'size', 'kind' => 'integer', 'filterable' => true],
        ];

        return [$former, [
            ['name' => 'a', 'kind' => 'text', 'max_length' => 90, 'filterable' => true],
            ['name' => 'c', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'b', 'kind' => 'reference', 'to' => 'unit'],
            ['name' => 'size', 'kind' => 'integer'],
            ['name' => 'place', 'kind' => 'structure', 'fields' => [self::CITY]],
            ['name' => 'places', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::described(self::CITY)]]],
            ['name' => 'scan', 'kind' => 'file'],
        ]];
    }

    /**
     * @param array<string, mixed> $members
     *
     * @return list<array<string, mixed>>
     */
    private static function threeTexts(array $members): array
    {
        return array_map(static fn(string $name): array => $members + ['name' => $name, 'kind' => 'text', 'max_length' => 200, 'filterable' => true], ['a', 'b', 'c']);
    }

    private function forget(string $type): void
    {
        new DbalTypeTables($this->connection)->drop(new TypeName($type), new MajorVersion(1));
        $id = $this->type($type)->id->value;

        foreach (['type_references' => 'type_id', 'type_versions' => 'type_id', 'types' => 'id'] as $table => $column) {
            $this->connection->delete($table, [$column => $id]);
        }
    }

    /** @return array<string, array{array<string, bool>, list<string>, list<string>}> of each table the columns and whether they have to have a value, the indexes and the foreign keys */
    private function tables(string $type): array
    {
        $tables = [];

        foreach ($this->names($type) as $name => $columns) {
            $table = $this->connection->createSchemaManager()->introspectTable(str_replace('data_', 'data_' . $type . '_', $name));
            $indexes = $keys = [];

            foreach ($table->getIndexes() as $index) {
                $indexes[] = implode(',', $index->getUnquotedColumns());
            }

            foreach ($table->getForeignKeys() as $key) {
                $keys[] = implode(',', $key->getUnquotedLocalColumns());
            }

            sort($indexes);
            $tables[$name] = [$columns, $indexes, $keys];
        }

        return $tables;
    }

    /** @return array<string, array<string, bool>> */
    private function names(string $type): array
    {
        $schema = $this->connection->createSchemaManager();
        $names = [];

        foreach ($schema->introspectTableNames() as $table) {
            $name = $table->getUnqualifiedName()->getValue();

            if (!str_starts_with($name, 'data_' . $type . '_')) {
                continue;
            }

            $columns = [];

            foreach ($schema->introspectTable($name)->getColumns() as $column) {
                $columns[$column->getObjectName()->getIdentifier()->getValue()] = $column->getNotnull();
            }

            ksort($columns);
            $names[str_replace('data_' . $type . '_', 'data_', $name)] = $columns;
        }

        ksort($names);

        return $names;
    }

    private function rows(string $table): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);

        return is_numeric($count) ? (int) $count : -1;
    }

    private static function filter(string $filter): ListParameters
    {
        return new ListParameters('', $filter, '', '', new PageSize(100));
    }

    /** @return list<int> */
    private function numbers(ListParameters $parameters): array
    {
        $numbers = [];

        foreach ($this->listObjects()(new TypeName('contract'), $parameters)->objects as $object) {
            $numbers[] = (int) substr($object->view->id->value, -12);
        }

        return $numbers;
    }

    private function content(string $type, int $number): ?string
    {
        return self::repository($this->connection)->find($this->type($type), new ObjectId(self::id($number)))?->content?->toJson();
    }

    private function type(string $name): Type
    {
        return new DbalTypeRepository($this->connection, new TypeDefinitionParser())->find(new TypeName($name)) ?? self::fail('The type is not there.');
    }

    private function isMariaDb(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function isSqlite(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
    }

    /** @param string $json with numbers in the place of the ids of objects */
    private static function json(string $json): string
    {
        return (string) preg_replace_callback('/"(\d\d?)"/', static fn(array $match): string => '"' . self::id((int) $match[1]) . '"', $json);
    }
}
