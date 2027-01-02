<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\Exception\ChangesNotReadable;
use App\Application\Access\Reader;
use App\Application\Files\DownloadFile;
use App\Application\Files\Exception\FileNotFound;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\GetObject;
use App\Application\Objects\GetReferrers;
use App\Application\Objects\GetRevision;
use App\Application\Objects\ListAudit;
use App\Application\Objects\ListChanges;
use App\Application\Objects\ListObjects;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ListRevisions;
use App\Application\Objects\ShownObject;
use App\Application\PageSize;
use App\Application\Types\SearchTypes;
use App\Application\Types\SearchWords;
use App\Application\Types\TypeSummary;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\StoredFile;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Tests\Application\Access\Readers;
use Ingot\JsonPointer;
use PHPUnit\Framework\Attributes\DataProvider;

/** Every way to an object agrees on which of them are there. */
final class RowsTest extends ObjectsConformanceTestCase
{
    private const int DELETED = 14;

    private const int NEVER = 19;

    /** The number of a contract, which is also that of its file. */
    private const array CONTRACTS = [
        11 => '{"unit": "1", "number": 1, "status": "open", "seat": {"city": "a"}, "tags": ["x", "z"], "parts": [{"level": 1}, {"level": 2}], "scan": "11"}',
        12 => '{"unit": "2", "number": 2, "status": "open", "seat": {"city": "b"}, "tags": ["y"], "parts": [{"level": 3}], "scan": "12"}',
        13 => '{"scan": "13"}',
        self::DELETED => '{"unit": "1", "number": 4, "scan": "14"}',
        15 => '{"unit": "1", "number": 5, "status": "closed", "seat": {"city": "b"}, "scan": "15"}',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $inner = ['classification' => 'public', 'description' => 'A field.'];
        $unit = ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit'];
        $this->define('unit', [['name' => 'name', 'kind' => 'text']]);
        $contract = $this->define('contract', [
            $unit,
            ['name' => 'number', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'status', 'kind' => 'text', 'max_length' => 9, 'filterable' => true],
            ['name' => 'seat', 'kind' => 'structure', 'fields' => [['name' => 'city', 'kind' => 'text', 'max_length' => 9, 'filterable' => true, 'searchable' => true] + $inner]],
            ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 9, 'filterable' => true, 'searchable' => true]],
            ['name' => 'parts', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [['name' => 'level', 'kind' => 'integer', 'filterable' => true] + $inner]]],
            ['name' => 'scan', 'kind' => 'file'],
        ], versioned: true, audited: true);
        $this->define('annex', [['name' => 'contract', 'kind' => 'reference', 'to' => 'contract', 'on_delete' => 'cascade', 'required' => true], $unit]);
        $this->define('letter', [
            ['name' => 'about', 'kind' => 'reference', 'to' => 'contract', 'on_delete' => 'clear'],
            ['name' => 'others', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'contract', 'on_delete' => 'clear']],
            $unit,
        ]);

        foreach ([1, 2] as $number) {
            $this->store('unit', $number, '{"name": "a"}');
        }

        foreach (self::CONTRACTS as $number => $json) {
            $facts = new FileFacts(new FileName('a.pdf'), new MediaType('application/pdf'), new FileSize(3), new FileHash(str_repeat('a', 64)));
            $file = StoredFile::upload(new FileId(self::id($number)), new FieldPath('scan'), $facts, new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-31')));
            $file->complete();
            new DbalFileRepository($this->connection)->add($contract, $file);
            $this->store('contract', $number, $json);
        }

        $this->delete($this->connection, 'contract', self::DELETED);
    }

    /** @param list<int> $visible */
    #[DataProvider('filters')]
    public function testEveryWayToAnObjectShowsTheSameOnes(string $filter, array $visible): void
    {
        // GIVEN
        $reader = Readers::with(['contract' => $filter, 'letter' => [], 'unit' => []], str_contains($filter, 'given.unit') ? ['unit' => self::id(1)] : []);
        $all = array_keys(self::CONTRACTS);
        $this->store('letter', 31, \sprintf('{"about": "11", "others": ["%s"]}', implode('", "', array_diff($all, [self::DELETED]))));
        $this->store('annex', 41, '{"contract": "11"}');
        $contract = new TypeName('contract');
        $first = new RevisionNumber(1);
        $size = new PageSize(5);

        // WHEN
        $letter = $this->object($reader, 'letter', 31, 'others{number}');
        $ways = [
            'one object' => $this->there(fn(int $number): mixed => $this->object($reader, 'contract', $number)),
            'a list, one by one' => $this->walk($reader, 'contract', 1),
            'a list in the reverse order' => array_reverse($this->walk($reader, 'contract', 1, '-id')),
            'opened references' => array_filter(array_values(array_diff($all, [self::DELETED])), static fn(int $number): bool => $letter->openedAt(JsonPointer::fromString('/others/' . array_search($number, array_values(array_diff($all, [self::DELETED])), true))) !== null),
            'revisions' => $this->there(fn(int $number): mixed => $this->useCase(ListRevisions::class)($reader, $contract, new ObjectId(self::id($number)), $size, null)),
            'a cursor beyond the revisions' => $this->there(fn(int $number): mixed => $this->useCase(ListRevisions::class)($reader, $contract, new ObjectId(self::id($number)), $size, $first)),
            'one revision' => $this->there(fn(int $number): mixed => $this->useCase(GetRevision::class)($reader, $contract, new ObjectId(self::id($number)), $first)),
            'the audit' => $this->there(fn(int $number): mixed => $this->useCase(ListAudit::class)($reader, $contract, new ObjectId(self::id($number)), $size, null)),
            'files' => $this->there(fn(int $number): mixed => $this->useCase(DownloadFile::class)($reader, $contract, new FileId(self::id($number)))),
            'the way to referrers' => $this->there(fn(int $number): mixed => $this->useCase(GetReferrers::class)($reader, $contract, new ObjectId(self::id($number)))),
        ];

        // THEN
        self::assertSame(array_fill_keys(array_keys($ways), $visible), array_map(array_values(...), $ways));
        $mine = array_values(array_intersect($visible, [11, 15]));
        self::assertSame($mine, $this->referrers($reader, 'unit', 1)['contract unit']);
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function filters(): iterable
    {
        yield 'a value of the token' => ['unit == given.unit', [11, 15]];
        yield 'a value of the filter' => ['number > 1', [12, 15]];
        yield 'nothing there' => ['number == null', [13]];
        yield 'another value or none' => ["status != 'open'", [13, 15]];
        yield 'either of two' => ['unit == given.unit or number == 2', [11, 12, 15]];
        yield 'none of two' => ['not (unit == given.unit or number == 2)', [13]];
        yield 'in a structure' => ["seat.city == 'b'", [12, 15]];
        yield 'an entry of a list' => ["tags == 'z'", [11]];
        yield 'no entry of a list' => ["not (tags == 'z')", [12, 13, 15]];
        yield 'an entry of a list of structures' => ['parts.level >= 2', [11, 12]];
        yield 'everything together' => ["unit == given.unit and seat.city == 'a' and tags == 'x' and parts.level == 2 and number in [1, 7]", [11]];
        yield 'one of some ids' => [\sprintf("id in ['%s', '%s', '%s']", self::id(12), self::id(self::DELETED), self::id(self::NEVER)), [12]];
        yield 'any other id' => [\sprintf("unit == given.unit and id != '%s'", self::id(11)), [15]];
        yield 'nothing at all' => ['number == 99', []];
    }

    public function testWithoutAFilterADeletedObjectSaysThatItWasThere(): void
    {
        // GIVEN
        $reader = $this->everybody();
        $contract = new TypeName('contract');
        $deleted = new ObjectId(self::id(self::DELETED));

        // THEN
        self::assertCount(2, $this->useCase(ListRevisions::class)($reader, $contract, $deleted, new PageSize(5), null)->revisions);
        self::assertCount(2, $this->useCase(ListAudit::class)($reader, $contract, $deleted, new PageSize(5), null)->entries);
        self::assertSame('a.pdf', $this->useCase(DownloadFile::class)($reader, $contract, new FileId(self::id(self::DELETED)))->facts->name->value);
        self::assertNotNull($this->useCase(ListChanges::class)($reader, $contract, new PageSize(5), null)->last);
        $this->expectException(ObjectIsDeleted::class);

        // WHEN
        $this->object($reader, 'contract', self::DELETED);
    }

    public function testChangesAreRefusedToWhoeverHasAFilter(): void
    {
        // THEN
        $this->expectException(ChangesNotReadable::class);

        // WHEN
        $this->useCase(ListChanges::class)(Readers::with(['contract' => 'number > 0']), new TypeName('contract'), new PageSize(5), null);
    }

    public function testNoFilterOrCursorOfACallerReachesFurther(): void
    {
        // GIVEN
        $reader = Readers::with(['contract' => 'unit == given.unit', 'unit' => []], ['unit' => self::id(1)]);
        $beyond = $this->page($this->everybody(), 'contract', 2, '-number')->next ?? '';
        $many = 'number in [' . implode(',', range(1, 100)) . ']';

        // THEN
        foreach ([\sprintf("unit == '%s'", self::id(2)) => [], \sprintf("unit == '%s' or number > 0", self::id(2)) => [11, 15], "seat.city == 'b' or tags == 'y' or parts.level > 0" => [11, 15], $many => [11, 15]] as $filter => $expected) {
            self::assertSame($expected, $this->walk($reader, 'contract', 1, filter: $filter), $filter);
        }

        self::assertSame([11], array_map(self::number(...), $this->page($reader, 'contract', 5, '-number', $beyond)->objects));
        self::assertSame([11, 15], $this->walk($reader, 'contract', 1, 'number'));
        self::assertSame([15, 11], $this->walk($reader, 'contract', 1, '-seat.city'));
    }

    public function testWhatIsLeftOutTakesNoPlaceAmongDependentsAndReferrers(): void
    {
        // GIVEN
        $reader = Readers::with(['contract' => [], 'unit' => [], 'annex' => 'unit == given.unit', 'letter' => 'unit == given.unit'], ['unit' => self::id(1)]);

        // Every second one is of the other unit, and that one is always the first.
        foreach (range(100, 143) as $number) {
            $this->store('annex', $number, \sprintf('{"contract": "%d", "unit": "%d"}', $number < 142 ? 11 : 12, 2 - $number % 2));
        }

        foreach (range(200, 219) as $number) {
            $this->store('letter', $number, \sprintf('{"about": "11", "others": ["12", "11"], "unit": "%d"}', 2 - $number % 2));
        }

        // WHEN
        $annexes = $this->object($reader, 'contract', 11, 'annex{unit}')->dependents()['annex'];
        $few = $this->object($reader, 'contract', 12, 'annex{unit}')->dependents()['annex'];
        $referrers = $this->referrers($reader, 'contract', 11);

        // THEN
        self::assertSame([range(101, 139, 2), true], [array_map(self::number(...), $annexes->objects), $annexes->next !== null]);
        self::assertSame([[143], null], [array_map(self::number(...), $few->objects), $few->next]);
        self::assertSame(['annex contract' => range(101, 119, 2), 'letter about' => range(201, 219, 2), 'letter others' => range(201, 219, 2)], $referrers);
    }

    public function testATypeWithoutARuleIsNowhere(): void
    {
        // GIVEN
        $reader = Readers::ofAll('annex', 'letter');
        $this->store('annex', 41, '{"contract": "11", "unit": "1"}');
        $names = fn(Reader $who): array => array_map(static fn(TypeSummary $type): string => $type->name->value, iterator_to_array($this->useCase(SearchTypes::class)($who, SearchWords::in(''), new PageSize(2), null)->types));

        // WHEN
        $annex = $this->object($reader, 'annex', 41, 'contract{number},unit{name}');

        // THEN
        self::assertSame(['annex', 'letter'], $names($reader));
        self::assertSame(['annex', 'contract'], $names($this->everybody()));
        self::assertNull($annex->openedAt(JsonPointer::fromString('/contract')));
        self::assertSame(\sprintf('{"contract":"%s","unit":"%s"}', self::id(11), self::id(1)), $annex->view->content->toJson());
        self::assertSame(['contract unit'], array_keys($this->referrers(Readers::ofAll('unit', 'contract'), 'unit', 1)));
    }

    private function store(string $type, int $number, string $json): void
    {
        $this->write($this->connection, $type, $number, (string) preg_replace_callback('~"(\d+)"~', static fn(array $match): string => '"' . self::id((int) $match[1]) . '"', $json));
    }

    /**
     * What is not there has to be refused in the words for an object that never was.
     *
     * @param callable(int): mixed $read
     *
     * @return list<int>
     */
    private function there(callable $read): array
    {
        $refusal = static function (int $number) use ($read): ?string {
            try {
                $read($number);

                return null;
            } catch (ObjectNotFound|RevisionNotFound|FileNotFound $refusal) {
                return $refusal::class . ' ' . $refusal->getMessage();
            }
        };
        $never = $refusal(self::NEVER);
        self::assertNotNull($never);
        $there = [];

        foreach (array_keys(self::CONTRACTS) as $number) {
            $words = $refusal($number);
            $words === null ? $there[] = $number : self::assertSame(strtr($never, [self::id(self::NEVER) => self::id($number)]), $words);
        }

        return $there;
    }

    private function object(Reader $reader, string $type, int $number, string $select = ''): ShownObject
    {
        return $this->useCase(GetObject::class)($reader, new TypeName($type), new ObjectId(self::id($number)), $select);
    }

    /** @return object{objects: list<ShownObject>, next: string|null} */
    private function page(Reader $reader, string $type, int $size, string $sort = '', string $cursor = '', string $filter = ''): object
    {
        $page = $this->useCase(ListObjects::class)($reader, new TypeName($type), new ListParameters('', $filter, $sort, $cursor, new PageSize($size)));

        return (object) ['objects' => iterator_to_array($page->objects, false), 'next' => $page->next];
    }

    /** @return list<int> every object, page by page */
    private function walk(Reader $reader, string $type, int $size, string $sort = '', string $filter = ''): array
    {
        $numbers = [];
        $cursor = '';

        do {
            $page = $this->page($reader, $type, $size, $sort, $cursor, $filter);
            array_push($numbers, ...array_map(self::number(...), $page->objects));
            $cursor = $page->next;
        } while ($cursor !== null);

        return $numbers;
    }

    /** @return array<string, list<int>> by the type and the field */
    private function referrers(Reader $reader, string $type, int $number): array
    {
        $found = [];

        foreach ($this->useCase(GetReferrers::class)($reader, new TypeName($type), new ObjectId(self::id($number))) as $referrers) {
            $found[$referrers->field->type->definition->name->value . ' ' . $referrers->field->field->path()] = array_map(self::number(...), iterator_to_array($referrers->ids, false));
        }

        ksort($found);

        return $found;
    }

    private static function number(ShownObject|ObjectId $object): int
    {
        return (int) substr($object instanceof ObjectId ? $object->value : $object->view->id->value, -12);
    }

    /**
     * As the service wires it.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function useCase(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
