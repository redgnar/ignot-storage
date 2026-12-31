<?php

declare(strict_types=1);

namespace App\Tests\Application\Migrations;

use App\Application\Access\FindAffectedProfiles;
use App\Application\Access\VisibleType;
use App\Application\Migrations\DryRunReport;
use App\Application\Migrations\FailedObject;
use App\Application\Migrations\FindingCount;
use App\Application\Migrations\Formula\FormulaParser;
use App\Application\Migrations\OutsideChecks;
use App\Application\Migrations\PlanMigration;
use App\Application\Migrations\TryMigration;
use App\Application\Objects\DependentIds;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectView;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\WriteObject;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Application\Types\ReferencedTypes;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\FileState;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Fake\InMemoryProfiles;
use App\Tests\Application\Access\Fake\InMemoryTokens;
use App\Tests\Application\Files\Fake\InMemoryFiles;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Migrations\MigrationTestCase;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

/** @phpstan-import-type Described from MigrationTestCase */
final class TryMigrationTest extends MigrationTestCase
{
    private InMemoryTypes $types;

    private InMemoryObjects $objects;

    private InMemoryFiles $files;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->objects = new InMemoryObjects();
        $this->files = new InMemoryFiles();
    }

    public function testItCountsWhatPassesAndNamesWhatDoesNot(): void
    {
        // GIVEN
        $this->define(['a' => self::TEXT, 'b' => self::TEXT, 'rows' => self::rows(['x' => self::TEXT])]);
        $this->write(1, '{"a":"1","rows":[{"x":"1"}]}');
        $this->write(2, '{"a":"one","b":"long","rows":[{"x":"y"},{"x":"z"}]}');
        $this->write(3, '{"b":"longer","rows":[{"x":"1"}]}');
        $this->write(4, '{"a":"two"}');
        $written = $this->objects->changes;

        // WHEN
        $report = $this->try(
            ['a' => ['kind' => 'integer'], 'b' => self::TEXT + ['max_length' => 5], 'rows' => self::rows(['x' => ['kind' => 'integer']])],
            [['cast' => ['field' => 'a']], ['cast' => ['field' => 'b', 'on_error' => 'null']], ['cast' => ['field' => 'rows.x']]],
        );

        // THEN
        self::assertSame([4, 2, 2, false], [$report->lookedAt(), $report->passed, $report->failed, $report->more]);
        self::assertSame(['b' => 1], $report->emptied);
        self::assertEquals([new FindingCount('a', 'mapping.type', 2), new FindingCount('rows.x', 'mapping.type', 1)], $report->findings());
        self::assertSame(
            [self::id(2) => ['/a', '/rows/0/x', '/rows/1/x'], self::id(4) => ['/a']],
            array_combine(
                array_map(static fn(FailedObject $one): string => $one->id->value, $report->failedObjects),
                array_map(static fn(FailedObject $one): array => array_map(static fn(MappingError $finding): string => $finding->pointer->toString(), $one->findings->errors), $report->failedObjects),
            ),
        );
        self::assertSame($written, $this->objects->changes);
    }

    /** What the values are is nobody's business here: a dry run has no profile. */
    public function testNoValueIsInTheReport(): void
    {
        // GIVEN
        $reference = ['kind' => 'reference', 'to' => 'unit'];
        $this->define(['x' => self::TEXT], 'unit');
        $this->define(['a' => self::TEXT, 'b' => self::TEXT, 'c' => self::TEXT, 'd' => self::TEXT, 'e' => self::TEXT, 'f' => self::TEXT, 'g' => ['kind' => 'integer'], 'l' => ['kind' => 'list', 'of' => self::TEXT]]);
        $this->write(1, '{"a":"secret","b":"secret","c":"secret","d":"secret","e":"secret","f":"secret","g":31337,"l":["secret","secret"]}');
        $cast = static fn(string $field): array => ['cast' => ['field' => $field]];

        // WHEN
        $report = $this->try(
            ['a' => ['kind' => 'integer'], 'b' => ['kind' => 'date'], 'c' => ['kind' => 'choice', 'options' => ['x']], 'd' => self::TEXT + ['max_length' => 1], 'e' => ['kind' => 'boolean'], 'f' => ['kind' => 'decimal', 'precision' => 3, 'scale' => 1], 'g' => ['kind' => 'integer', 'max' => 5], 'l' => ['kind' => 'list', 'of' => ['kind' => 'datetime']], 'n' => ['kind' => 'integer'], 'o' => $reference],
            [...array_map($cast, ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'l']), ['set' => ['field' => 'n', 'value' => 'number(old.a)']], ['set' => ['field' => 'o', 'value' => 'old.a']]],
        );

        // THEN
        self::assertCount(10, $report->findings());

        foreach ($report->failedObjects as $object) {
            foreach ($object->findings as $finding) {
                self::assertStringNotContainsString('secret', $finding->message);
                self::assertStringNotContainsString('31337', $finding->message);
            }
        }
    }

    public function testOnlySoManyAreNamed(): void
    {
        // GIVEN
        $fields = static fn(string $kind): array => array_combine(array_map(static fn(int $one): string => 'f' . $one, range(1, 11)), array_fill(0, 11, ['kind' => $kind]));
        $this->define($fields('text'));

        foreach (range(1, DryRunReport::NAMED + 1) as $number) {
            $this->write($number, json_encode(array_fill_keys(array_keys($fields('text')), 'x'), \JSON_THROW_ON_ERROR));
        }

        // WHEN
        $report = $this->try($fields('integer'), array_map(static fn(string $field): array => ['cast' => ['field' => $field]], array_keys($fields('text'))));

        // THEN
        self::assertSame([21, 0, 21, false], [$report->lookedAt(), $report->passed, $report->failed, $report->more]);
        self::assertCount(DryRunReport::NAMED, $report->failedObjects);
        self::assertCount(DryRunReport::FINDINGS_OF_ONE, $report->failedObjects[0]->findings);
        self::assertSame(array_fill(0, 11, 21), array_map(static fn(FindingCount $one): int => $one->objects, $report->findings()));
    }

    #[TestWith([0, false])]
    #[TestWith([TryMigration::PORTION, false])]
    #[TestWith([TryMigration::PORTION + 1, false])]
    #[TestWith([TryMigration::MAX_OBJECTS, false])]
    #[TestWith([TryMigration::MAX_OBJECTS + 1, true])]
    public function testItLooksAtTheFirstObjectsById(int $objects, bool $more): void
    {
        // GIVEN
        $this->define(['a' => self::TEXT]);
        $many = new class ($objects) implements ObjectReader, ObjectSnapshot {
            /** @param int $objects their numbers count from 1 */
            public function __construct(private readonly int $objects) {}

            public function read(ObjectQuery $query): ObjectViews
            {
                $by = new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable());

                return new ObjectViews(false, ...array_map(
                    static fn(ObjectId $id): ObjectView => new ObjectView($id, new RevisionNumber(1), $by, $by, $query->fields, new ObjectContent($query->fields)),
                    iterator_to_array($query->ids ?? new ObjectIds(), false),
                ));
            }

            public function snapshot(\Closure $work): mixed
            {
                return $work($this);
            }

            public function ids(ObjectQuery $query): ObjectIds
            {
                $first = $query->after === null ? 1 : (int) substr($query->after->id->value, -12) + 1;
                $last = min($this->objects, $first + ($query->size->value ?? $this->objects) - 1);

                return new ObjectIds(...array_map(static fn(int $number): ObjectId => new ObjectId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number)), $first > $last ? [] : range($first, $last)));
            }

            public function firstDependents(VisibleType $type, ObjectIds $owners, int $each): DependentIds
            {
                return new DependentIds();
            }

            public function files(Type $type, FileIds $ids): StoredFiles
            {
                return new StoredFiles();
            }
        };

        // WHEN
        $report = $this->try(['b' => self::TEXT], [['rename' => ['from' => 'a', 'to' => 'b']]], objects: $many);

        // THEN
        self::assertSame([min($objects, TryMigration::MAX_OBJECTS), $more], [$report->passed, $report->more]);
    }

    /** @param int $seconds how long each object takes */
    #[TestWith([1, 8, true])]
    #[TestWith([4, 1, true])]
    #[TestWith([100, 0, true])]
    #[TestWith([0, 25, false])]
    public function testAWorkerIsNotHeldForLong(int $seconds, int $expected, bool $more): void
    {
        // GIVEN
        $this->define(['a' => self::TEXT]);
        array_map(fn(int $number) => $this->write($number, '{}'), range(1, 25));
        $clock = new class ($seconds) implements ClockInterface {
            private int $now = 0;

            public function __construct(private readonly int $seconds) {}

            public function now(): \DateTimeImmutable
            {
                $now = new \DateTimeImmutable('@' . $this->now);
                $this->now += $this->seconds;

                return $now;
            }
        };

        // WHEN
        $report = $this->try(['b' => self::TEXT], [['rename' => ['from' => 'a', 'to' => 'b']]], $clock);

        // THEN
        self::assertSame([$expected, $more], [$report->passed, $report->more]);
    }

    public function testOnlyNewReferencesAreLookedFor(): void
    {
        // GIVEN
        $unit = ['kind' => 'reference', 'to' => 'unit'];
        $this->define(['x' => self::TEXT], 'unit');
        $this->write(7, '{}', 'unit');
        $this->define(['a' => $unit, 'to' => self::TEXT, 'more' => self::rows(['to' => self::TEXT])]);
        $this->write(1, \sprintf('{"a":"%1$s","to":"%1$s","more":[{"to":"%1$s"},{"to":"%2$s"}]}', self::id(7), self::id(8)));
        $this->write(2, \sprintf('{"to":"%s"}', self::id(9)));
        $this->write(3, '{"to":"x"}');

        // WHEN
        $report = $this->try(
            ['b' => $unit, 'to' => self::TEXT, 'unit' => $unit, 'more' => self::rows(['to' => self::TEXT, 'unit' => $unit])],
            [['rename' => ['from' => 'a', 'to' => 'b']], ['set' => ['field' => 'unit', 'value' => 'old.to']], ['set' => ['field' => 'more.unit', 'value' => 'old.more.to']]],
        );

        // THEN
        self::assertSame([
            self::id(1) => ['/more/1/unit object.no_such_target' => 'There is no object of the type "unit" with this id.'],
            self::id(2) => ['/unit object.no_such_target' => 'There is no object of the type "unit" with this id.'],
            self::id(3) => ['/unit object.value_not_valid' => $report->failedObjects[2]->findings->errors[0]->message],
        ], self::failures($report));
    }

    public function testFilesAreHeldToNarrowerLimits(): void
    {
        // GIVEN
        $file = ['kind' => 'file'];
        $this->define(['scan' => $file, 'pages' => ['kind' => 'list', 'of' => $file], 'other' => $file]);
        $this->file(1, 'scan', 11, 'image/png');
        $this->file(2, 'pages', 10, 'image/png');
        $this->file(3, 'pages', 11, 'application/pdf');
        $this->file(4, 'other', 99, 'text/plain');
        $this->write(1, \sprintf('{"scan":"%s","pages":["%s","%s"],"other":"%s"}', ...array_map(self::id(...), [1, 2, 3, 4])));

        // WHEN
        $report = $this->try(
            ['scan' => $file + ['max_size' => 10], 'pages' => ['kind' => 'list', 'of' => $file + ['max_size' => 11, 'media_types' => ['image/png']]], 'other' => $file],
            [['cast' => ['field' => 'scan']], ['cast' => ['field' => 'pages']]],
        );

        // THEN
        self::assertSame(['/scan migration.file_not_allowed', '/pages/1 migration.file_not_allowed'], array_keys(self::failures($report)[self::id(1)]));
        self::assertEquals([new FindingCount('scan', 'migration.file_not_allowed', 1), new FindingCount('pages', 'migration.file_not_allowed', 1)], $report->findings());
        self::assertSame([3], $this->objects->fileReads);
    }

    public function testTheDefinitionIsHeldToTheOtherTypesToo(): void
    {
        // GIVEN
        $this->define(['a' => self::TEXT, 'b' => self::TEXT]);
        $this->define(['of' => ['kind' => 'reference', 'to' => 'contract', 'required' => true, 'on_delete' => 'cascade']], 'part');

        try {
            // WHEN
            $this->try(['part' => self::TEXT, 'to' => ['kind' => 'reference', 'to' => 'nothing']], [], members: ['erasable' => true]);
            self::fail('It was accepted.');
        } catch (MigrationNotValid $refusal) {
            // THEN
            self::assertSame([
                '/definition/fields migration.step_missing',
                '/definition/fields/1/to definition.unknown_type',
                '/definition/erasable definition.not_erasable',
                '/definition/fields/0/name definition.name_taken',
            ], array_keys(self::findings($refusal->findings)));
        }
    }

    public function testTheTypeHasToBeThere(): void
    {
        $this->expectException(TypeNotFound::class);
        $this->try(['a' => self::TEXT], []);
    }

    /**
     * @param array<string, Described> $new
     * @param list<array<string, array<string, string>>> $steps
     * @param array<string, mixed> $members of the definition
     */
    private function try(array $new, array $steps, ?ClockInterface $clock = null, array $members = [], ?ObjectReader $objects = null): DryRunReport
    {
        $request = new MigrationDocuments(new TypeDefinitionParser())->parse(json_encode(['definition' => self::document($new, $members), 'steps' => $steps, 'dry_run' => true], \JSON_THROW_ON_ERROR));

        return new TryMigration(
            new GetType($this->types),
            new PlanMigration(new FormulaParser(), new ReferencedTypes($this->types, $this->objects)),
            $objects ?? $this->objects,
            new OutsideChecks($this->objects),
            new FindAffectedProfiles(new InMemoryProfiles(new InMemoryTokens())),
            $clock ?? new MockClock(),
        )(new TypeName('contract'), $request);
    }

    /** @param array<string, Described> $fields */
    private function define(array $fields, string $name = 'contract'): void
    {
        $type = Type::define($this->types->nextId(), self::definition($fields, ['name' => $name]), new \DateTimeImmutable());
        $type->activate();
        $this->types->save($type);
        $this->objects->know($type);
    }

    private function write(int $number, string $json, string $type = 'contract'): void
    {
        new WriteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects->saving($this->files), new MockClock())(new TypeName($type), new ObjectId(self::id($number)), new ObjectDocument($json), new CallerIdentity('anna'));
    }

    private function file(int $number, string $field, int $size, string $type): void
    {
        $this->files->add(new GetType($this->types)(new TypeName('contract')), new StoredFile(new FileId(self::id($number)), new FieldPath($field), new FileFacts(new FileName('x'), new MediaType($type), new FileSize($size), new FileHash(str_repeat('a', 64))), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable()), FileState::Stored));
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }

    /** @return array<string, array<string, string>> what is wrong with each object, by its id */
    private static function failures(DryRunReport $report): array
    {
        $failures = [];

        foreach ($report->failedObjects as $object) {
            $failures[$object->id->value] = self::findings($object->findings);
        }

        return $failures;
    }
}
