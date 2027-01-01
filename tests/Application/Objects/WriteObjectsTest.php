<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Objects\CheckValues;
use App\Application\Objects\Exception\DeletionTooLarge;
use App\Application\Objects\Exception\WritesRefused;
use App\Application\Objects\UniqueCheck;
use App\Application\Objects\WriteFinding;
use App\Application\Objects\WriteObjects;
use App\Application\Objects\WrittenObject;
use App\Application\Types\GetType;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\StoredFile;
use App\Domain\Migrations\MigrationId;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Document\WritesDocuments;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\UniqueFields;
use App\Tests\Application\Files\Fake\InMemoryFiles;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use Symfony\Component\Clock\MockClock;

/** Units, their contracts that keep them, their desks that go with them and their notes that only lose them. */
final class WriteObjectsTest extends DefinitionTestCase
{
    private InMemoryTypes $types;

    private InMemoryObjects $objects;

    private InMemoryFiles $files;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->objects = new InMemoryObjects();
        $this->files = new InMemoryFiles();
        $unit = static fn(string $rule): \stdClass => self::field(['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => $rule, 'required' => $rule === 'cascade']);
        $this->defineType('unit', [self::field(['name' => 'title']), self::field(['name' => 'parent', 'kind' => 'reference', 'to' => 'unit'])]);
        $this->defineType('contract', [self::field(['name' => 'number', 'required' => true]), $unit('refuse'), self::field(['name' => 'scan', 'kind' => 'file'])]);
        $this->defineType('desk', [self::field(['name' => 'title']), $unit('cascade')]);
        $this->defineType('note', [self::field(['name' => 'title']), $unit('clear')]);
    }

    public function testObjectsCanPointAtThoseMadeBesideThem(): void
    {
        // WHEN
        $written = $this->write(['put', 'contract', 1, ['number' => 'A', 'unit' => 1]], ['put', 'unit', 1, ['parent' => 2]], ['put', 'unit', 2, ['parent' => 1]]);

        // THEN
        self::assertSame(['contract 1 1', 'unit 1 1', 'unit 2 1'], $written);
        self::assertSame(['create contract 1', 'create unit 1', 'create unit 1'], $this->objects->changes);
    }

    public function testSendingThemAgainChangesNothing(): void
    {
        // GIVEN
        $this->write(['put', 'unit', 1, []], ['put', 'desk', 1, ['unit' => 1]], ['put', 'contract', 1, ['number' => 'A', 'unit' => 1]]);
        $writes = [['put', 'unit', 2, []], ['put', 'contract', 1, ['number' => 'A', 'unit' => 2], 1], ['delete', 'unit', 1, null, 1]];
        $first = $this->write(...$writes);
        $changes = $this->objects->changes;

        // WHEN
        $second = $this->write(...$writes);

        // THEN
        self::assertSame(['unit 2 1', 'contract 1 2', 'unit 1 2'], $first);
        self::assertSame($first, $second);
        self::assertSame($changes, $this->objects->changes);
        self::assertNull($this->content('desk', 1));
    }

    public function testTheyAreSavedInTheOrderTheyWereSentAndWhatADeletionTakesAlongComesWithTheFirstOne(): void
    {
        // GIVEN
        $this->write(['put', 'unit', 1, []], ['put', 'unit', 2, []], ['put', 'desk', 1, ['unit' => 2]], ['put', 'note', 1, ['title' => 'a', 'unit' => 1]]);
        $before = \count($this->objects->changes);

        // WHEN
        $this->write(['put', 'unit', 3, []], ['delete', 'unit', 2, null], ['put', 'contract', 1, ['number' => 'A']], ['delete', 'unit', 1, null]);

        // THEN
        self::assertSame(['create unit 1', 'delete unit 2', 'delete desk 2', 'update note 2', 'create contract 1', 'delete unit 2'], \array_slice($this->objects->changes, $before));
        self::assertSame('{"title":"a"}', $this->content('note', 1));
    }

    /** What is put has the content that was sent, whatever a deletion would do to it alone. */
    public function testADeletionNeitherTakesAlongNorClearsWhatIsPut(): void
    {
        // GIVEN
        $this->write(['put', 'unit', 1, []], ['put', 'unit', 2, []], ['put', 'desk', 1, ['unit' => 1]], ['put', 'note', 1, ['title' => 'a', 'unit' => 1]], ['put', 'contract', 1, ['number' => 'A', 'unit' => 1]]);

        // WHEN
        $written = $this->write(['delete', 'unit', 1, null], ['put', 'desk', 1, ['unit' => 2]], ['put', 'note', 1, ['title' => 'b']], ['put', 'contract', 1, ['number' => 'A', 'unit' => 2]]);

        // THEN
        self::assertSame(['unit 1 2', 'desk 1 2', 'note 1 2', 'contract 1 2'], $written);
        self::assertSame(\sprintf('{"unit":"%s"}', self::id(2)), $this->content('desk', 1));
        self::assertSame('{"title":"b"}', $this->content('note', 1));
    }

    public function testWhatIsPutCannotPointAtWhatIsDeletedOrTakenAlong(): void
    {
        // GIVEN
        $this->defineType('drawer', [self::field(['name' => 'desk', 'kind' => 'reference', 'to' => 'desk'])]);
        $this->write(['put', 'unit', 1, []], ['put', 'desk', 1, ['unit' => 1]], ['put', 'desk', 2, ['unit' => 1]], ['put', 'note', 1, ['unit' => 1]]);
        $before = $this->objects->changes;

        // WHEN
        $refusal = $this->refusal(['delete', 'unit', 1, null], ['put', 'desk', 1, ['unit' => 1]], ['put', 'note', 1, ['title' => 'b', 'unit' => 1]], ['put', 'drawer', 1, ['desk' => 2]]);

        // THEN
        self::assertSame([['/writes/1/put/content/unit', 'object.no_such_target'], ['/writes/2/put/content/unit', 'object.no_such_target'], ['/writes/3/put/content/desk', 'object.no_such_target']], self::findings($refusal));
        self::assertFalse($refusal->isOfTheStore());
        self::assertSame($before, $this->objects->changes);
    }

    public function testObjectsThatKeepEachOtherAreDeletedTogether(): void
    {
        // GIVEN
        $this->write(['put', 'unit', 1, ['parent' => 2]], ['put', 'unit', 2, ['parent' => 1]], ['put', 'contract', 1, ['number' => 'A', 'unit' => 2]]);

        // THEN
        self::assertSame(['unit 1 2', 'unit 2 2', 'contract 1 2'], $this->write(['delete', 'unit', 1, null], ['delete', 'unit', 2, null], ['delete', 'contract', 1, null]));
    }

    public function testEachDeletionSaysWhatIsInItsWay(): void
    {
        // GIVEN
        $this->write(['put', 'unit', 1, []], ['put', 'unit', 2, []], ['put', 'unit', 3, []], ['put', 'contract', 1, ['number' => 'A', 'unit' => 1]], ['put', 'contract', 2, ['number' => 'B', 'unit' => 3]], ['put', 'contract', 3, ['number' => 'C', 'unit' => 3]]);

        // WHEN
        $refusal = $this->refusal(['delete', 'unit', 1, null], ['delete', 'unit', 2, null], ['delete', 'unit', 3, null], ['delete', 'contract', 2, null]);

        // THEN
        self::assertSame([['/writes/0/delete/id', 'object.referenced'], ['/writes/2/delete/id', 'object.referenced']], self::findings($refusal));
        self::assertTrue($refusal->isOfTheStore());
        $ids = array_map(static fn(WriteFinding $one): array => array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($one->referrers->ids ?? new ObjectIds(), false)), iterator_to_array($refusal->findings, false));
        self::assertSame([[self::id(1)], [self::id(3)]], $ids);
    }

    public function testEverythingWrongIsNamedAtOnce(): void
    {
        // GIVEN
        $this->write(['put', 'unit', 1, []], ['put', 'unit', 2, []]);
        $this->write(['delete', 'unit', 2, null]);
        $migrating = new GetType($this->types)(new TypeName('note'));
        $migrating->beginMigration(new MigrationId(self::id(9)));
        $this->types->save($migrating);
        $before = $this->objects->changes;

        // WHEN
        $refusal = $this->refusal(
            ['put', 'contract', 1, ['number' => 1, 'other' => 2]],
            ['put', 'unit', 1, ['title' => 'b'], 7],
            ['put', 'unit', 2, []],
            ['put', 'unit', 3, [], 1],
            ['delete', 'unit', 4, null],
            ['delete', 'note', 1, null],
            ['put', 'nothing', 1, []],
        );

        // THEN
        self::assertEqualsCanonicalizing([
            ['/writes/0/put/content/number', 'mapping.type'],
            ['/writes/0/put/content/other', 'object.unknown_field'],
            ['/writes/1/put/expected_revision', 'object.unexpected_revision'],
            ['/writes/2/put/id', 'object.deleted'],
            ['/writes/3/put/expected_revision', 'object.unexpected_revision'],
            ['/writes/4/delete/id', 'object.not_found'],
            ['/writes/5/delete/type', 'object.type_is_migrating'],
            ['/writes/6/put/type', 'object.no_such_type'],
        ], self::findings($refusal));
        self::assertFalse($refusal->isOfTheStore());
        self::assertSame($before, $this->objects->changes);
    }

    public function testOnlyWhatIsStoredCanBeInTheWay(): void
    {
        // GIVEN
        $this->write(['put', 'unit', 1, []]);

        // WHEN
        $refusal = $this->refusal(['put', 'unit', 1, ['title' => 'a'], 5]);

        // THEN
        self::assertTrue($refusal->isOfTheStore());
    }

    public function testAFileBelongsToTheFirstObjectThatNamesIt(): void
    {
        // GIVEN
        $this->upload(1);
        $this->upload(2);
        $this->write(['put', 'contract', 1, ['number' => 'A', 'scan' => 1]]);

        // WHEN
        $moved = $this->refusal(['put', 'contract', 1, ['number' => 'A']], ['put', 'contract', 2, ['number' => 'B', 'scan' => 1]]);
        $shared = $this->refusal(['put', 'contract', 2, ['number' => 'B', 'scan' => 2]], ['put', 'contract', 3, ['number' => 'C', 'scan' => 2]]);

        // THEN
        self::assertSame([['/writes/1/put/content/scan', 'object.file_of_another_object']], self::findings($moved));
        self::assertSame([['/writes/1/put/content/scan', 'object.file_of_another_object']], self::findings($shared));
        self::assertTrue($this->file(1)->isStored());
        self::assertNull($this->file(2)->object);
    }

    public function testFilesGoWithTheObjectsThatAreWritten(): void
    {
        // GIVEN
        foreach ([1, 2, 3] as $number) {
            $this->upload($number);
        }

        $this->write(['put', 'contract', 1, ['number' => 'A', 'scan' => 1]], ['put', 'contract', 2, ['number' => 'B', 'scan' => 2]]);

        // WHEN
        $this->write(['put', 'contract', 1, ['number' => 'A', 'scan' => 3]], ['delete', 'contract', 2, null]);

        // THEN
        self::assertSame([true, true, false], [$this->file(1)->isRemoved(), $this->file(2)->isRemoved(), $this->file(3)->isRemoved()]);
        self::assertSame(self::id(1), $this->file(3)->object?->value);
    }

    public function testAValueIsFreeOnlyForThoseAfterTheOneThatGivesItUp(): void
    {
        // GIVEN
        $this->defineLabels();
        $this->write(['put', 'unit', 1, []], ['put', 'unit', 2, []], ['put', 'label', 1, ['number' => 'A', 'unit' => 2]], ['put', 'label', 2, ['number' => 'B', 'unit' => 2]], ['put', 'label', 3, ['number' => 'C', 'unit' => 1]]);

        // WHEN
        $refusal = $this->refusal(['put', 'label', 4, ['number' => 'A', 'unit' => 2]], ['put', 'label', 5, ['number' => 'B', 'unit' => 2]], ['put', 'label', 6, ['number' => 'C', 'unit' => 2]], ['put', 'label', 1, ['number' => 'D', 'unit' => 2]], ['delete', 'label', 2, null], ['delete', 'unit', 1, null]);
        $written = $this->write(['put', 'label', 1, ['number' => 'D', 'unit' => 2]], ['delete', 'label', 2, null], ['delete', 'unit', 1, null], ['put', 'label', 4, ['number' => 'A', 'unit' => 2]], ['put', 'label', 5, ['number' => 'B', 'unit' => 2]], ['put', 'label', 6, ['number' => 'C', 'unit' => 2]]);

        // THEN
        self::assertSame([['/writes/0/put/content/number', 'object.value_taken'], ['/writes/1/put/content/number', 'object.value_taken'], ['/writes/2/put/content/number', 'object.value_taken']], self::findings($refusal));
        self::assertTrue($refusal->isOfTheStore());

        foreach ($refusal->findings as $place => $finding) {
            self::assertSame(self::id($place + 1), $finding->holder?->value);
            self::assertSame(\sprintf('The object "%s" has the same value in "number". It gives that up later in this request.', self::id($place + 1)), $finding->message);
        }

        self::assertSame(['label 1 2', 'label 2 2', 'unit 1 2', 'label 4 1', 'label 5 1', 'label 6 1'], $written);
    }

    public function testTheSameValueForTwoOfThemIsNeverRight(): void
    {
        // GIVEN
        $this->defineLabels();
        $this->write(['put', 'unit', 2, []], ['put', 'label', 1, ['number' => 'A', 'unit' => 2]]);

        // WHEN
        $refusals = [
            $this->refusal(['put', 'label', 2, ['number' => 'B', 'unit' => 2]], ['put', 'label', 3, ['number' => 'B', 'unit' => 2]]),
            $this->refusal(['put', 'label', 2, ['number' => 'A', 'unit' => 2]], ['put', 'label', 1, ['number' => 'A', 'size' => 1, 'unit' => 2]]),
            $this->refusal(['put', 'label', 2, ['number' => 'C', 'size' => 0.0, 'unit' => 2]], ['put', 'label', 3, ['number' => 'D', 'size' => -0.0, 'unit' => 2]], ['put', 'label', 4, ['number' => 'A', 'unit' => 2]]),
        ];

        // THEN
        self::assertSame([
            [['/writes/1/put/content/number', 'object.value_taken']],
            [['/writes/0/put/content/number', 'object.value_taken']],
            [['/writes/1/put/content/size', 'object.value_taken'], ['/writes/2/put/content/number', 'object.value_taken']],
        ], array_map(self::findings(...), $refusals));
        self::assertSame([false, false, false], array_map(static fn(WritesRefused $refusal): bool => $refusal->isOfTheStore(), $refusals));
        self::assertNull($this->content('label', 2));
    }

    public function testAnObjectThatOnlyLosesAReferenceKeepsItsValues(): void
    {
        // GIVEN
        $this->defineLabels('clear');
        $this->write(['put', 'unit', 1, []], ['put', 'label', 1, ['number' => 'A', 'unit' => 1]]);

        // WHEN
        $refusal = $this->refusal(['delete', 'unit', 1, null], ['put', 'label', 2, ['number' => 'A']]);

        // THEN
        self::assertSame([['/writes/1/put/content/number', 'object.value_taken']], self::findings($refusal));
        self::assertSame(\sprintf('The object "%s" has the same value in "number".', self::id(1)), array_first(iterator_to_array($refusal->findings))?->message);
    }

    public function testWhatAnUnfinishedChangeMakesUniqueIsCheckedToo(): void
    {
        // GIVEN
        $this->objects->unfinished = [new UniqueCheck(new UniqueFields(new FieldName('title')), true)];

        // WHEN
        $refusal = $this->refusal(['put', 'unit', 1, ['title' => 'a']], ['put', 'unit', 2, ['title' => 'a']]);

        // THEN
        self::assertSame([['/writes/1/put/content/title', 'object.value_taken']], self::findings($refusal));
        self::assertSame(\sprintf('The object "%s" has the same value in "title". That is refused because of a change of the type that is not finished. Both are in this request.', self::id(1)), array_first(iterator_to_array($refusal->findings))?->message);
    }

    public function testAThousandObjectsChangeAtMostWithThoseADeletionTakesAlong(): void
    {
        // GIVEN
        $this->write(['put', 'unit', 1, []]);

        foreach (array_chunk(range(1, 998), 500) as $numbers) {
            $this->write(...array_map(static fn(int $number): array => ['put', 'desk', $number, ['unit' => 1]], $numbers));
        }

        // WHEN
        try {
            $this->write(['delete', 'unit', 1, null], ['put', 'unit', 2, []], ['put', 'unit', 3, []]);
            self::fail('Too much was written.');
        } catch (DeletionTooLarge $refusal) {
            self::assertStringContainsString('more than 1000 objects', $refusal->getMessage());
        }

        self::assertSame([['/writes/0/delete/expected_revision', 'object.unexpected_revision']], self::findings($this->refusal(['delete', 'unit', 1, null, 7], ['put', 'unit', 2, []], ['put', 'unit', 3, []])));

        // THEN
        self::assertSame(['unit 1 2', 'unit 2 1'], $this->write(['delete', 'unit', 1, null], ['put', 'unit', 2, []]));
    }

    /** @param array{string, string, int, array<string, mixed>|null, 4?: int} ...$writes */
    private function refusal(array ...$writes): WritesRefused
    {
        try {
            $this->write(...$writes);
        } catch (WritesRefused $refusal) {
            return $refusal;
        }

        self::fail('The writes were accepted.');
    }

    /** @return list<array{string, string}> */
    private static function findings(WritesRefused $refusal): array
    {
        return array_map(static fn(WriteFinding $one): array => [$one->at->toString(), $one->code], iterator_to_array($refusal->findings, false));
    }

    /**
     * @param array{string, string, int, array<string, mixed>|null, 4?: int} ...$writes a number is the id of what a reference or a file names
     *
     * @return list<string> the type, the number and the revision of each
     */
    private function write(array ...$writes): array
    {
        $documents = [];

        foreach ($writes as $write) {
            $content = $write[3];

            foreach (['unit', 'parent', 'desk', 'scan'] as $name) {
                if (\is_int($content[$name] ?? null)) {
                    $content[$name] = self::id($content[$name]);
                }
            }

            $documents[] = [$write[0] => ['type' => $write[1], 'id' => self::id($write[2])] + ($content === null ? [] : ['content' => (object) $content]) + (isset($write[4]) ? ['expected_revision' => $write[4]] : [])];
        }

        $written = new WriteObjects(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects->deleting($this->types, $this->files), $this->objects->savingMany($this->files), new CheckValues($this->objects), new MockClock('2027-01-01 10:00:00'))(
            new WritesDocuments()->parse(json_encode(['writes' => $documents], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)),
            new CallerIdentity('anna'),
        );

        return array_map(static fn(WrittenObject $one): string => \sprintf('%s %d %d', $one->key->type->value, (int) substr($one->key->id->value, -12), $one->revision->value), iterator_to_array($written, false));
    }

    private function upload(int $number): void
    {
        $file = StoredFile::upload(new FileId(self::id($number)), new FieldPath('scan'), new FileFacts(new FileName('a.pdf'), new MediaType('application/pdf'), new FileSize(1), new FileHash(str_repeat('0', 64))), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable()));
        $file->complete();
        $this->files->add(new GetType($this->types)(new TypeName('contract')), $file);
    }

    private function file(int $number): StoredFile
    {
        return $this->files->find(new GetType($this->types)(new TypeName('contract')), new FileId(self::id($number))) ?? self::fail('The file is not there.');
    }

    private function content(string $type, int $number): ?string
    {
        return $this->objects->find(new GetType($this->types)(new TypeName($type)), new ObjectId(self::id($number)))?->content?->toJson();
    }

    private function defineLabels(string $rule = 'cascade'): void
    {
        $this->defineType('label', [
            self::field(['name' => 'number', 'max_length' => 20, 'filterable' => true, 'required' => true]),
            self::field(['name' => 'size', 'kind' => 'decimal', 'precision' => 5, 'scale' => 2, 'filterable' => true]),
            self::field(['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => $rule, 'required' => $rule === 'cascade']),
        ], [['number'], ['size']]);
    }

    /**
     * @param list<\stdClass> $fields
     * @param list<list<string>> $unique
     */
    private function defineType(string $name, array $fields, array $unique = []): void
    {
        $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document(['name' => $name, 'fields' => $fields, 'unique' => $unique])), new \DateTimeImmutable());
        $type->activate();
        $this->types->save($type);
        $this->objects->know($type);
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }
}
