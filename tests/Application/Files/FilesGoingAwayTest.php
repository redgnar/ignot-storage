<?php

declare(strict_types=1);

namespace App\Tests\Application\Files;

use App\Application\Access\VisibleTypes;
use App\Application\Files\CheckFiles;
use App\Application\Files\DownloadFile;
use App\Application\Files\FileFinding;
use App\Application\Files\FileUpload;
use App\Application\Files\LocalFile;
use App\Application\Files\PurgedFile;
use App\Application\Files\PurgeFiles;
use App\Application\Files\StoragePlace;
use App\Application\Files\TypesWithFiles;
use App\Application\Files\UploadFile;
use App\Application\Objects\DeleteObject;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Objects\WriteObject;
use App\Application\Types\ActiveTypes;
use App\Application\Types\GetType;
use App\Domain\Files\Exception\FileIsRemoved;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Files\Fake\InMemoryFiles;
use App\Tests\Application\Files\Fake\InMemoryStorage;
use App\Tests\Application\Files\Fake\PathInspector;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Objects\Fake\NoFormerOwners;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

final class FilesGoingAwayTest extends DefinitionTestCase
{
    private InMemoryTypes $types;

    private InMemoryFiles $files;

    private InMemoryStorage $storage;

    private InMemoryObjects $objects;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->files = new InMemoryFiles();
        $this->storage = new InMemoryStorage();
        $this->objects = new InMemoryObjects();
        $this->clock = new MockClock('2026-12-30 12:00:00');
        $scan = self::field(['name' => 'scan', 'kind' => 'file']);

        foreach (['kept' => ['versioned' => true, 'erasable' => true, 'fields' => [$scan]], 'note' => ['fields' => [self::field([])]], 'plain' => ['erasable' => true, 'fields' => [$scan]]] as $name => $members) {
            $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document(['name' => $name] + $members)), $this->clock->now());
            $type->activate();
            $this->types->save($type);
        }
    }

    /** @param list<int> $left */
    #[TestWith(['plain', [2]])]
    #[TestWith(['kept', [1, 2]])]
    public function testAFileThatIsReplacedStaysOnlyWithItsRevision(string $type, array $left): void
    {
        // GIVEN
        $this->upload($type, 1);
        $this->upload($type, 2);
        $this->write($type, 1);

        // WHEN
        $this->write($type, 2);

        // THEN
        self::assertSame($left, $this->available($type));
        $this->clock->modify('+3 hours');
        $this->purge();
        self::assertCount(\count($left), $this->storage->places);
    }

    /** @param list<int> $left */
    #[TestWith(['plain', false, []])]
    #[TestWith(['plain', true, []])]
    #[TestWith(['kept', false, [1, 2]])]
    #[TestWith(['kept', true, []])]
    public function testTheFilesOfAnObjectGoWithItWhenItCannotComeBack(string $type, bool $erase, array $left): void
    {
        // GIVEN
        $this->upload($type, 1);
        $this->write($type, 1);

        if ($type === 'kept') {
            $this->upload($type, 2);
            $this->write($type, 2);
        }

        // WHEN
        $this->delete($type, $erase);

        // THEN
        self::assertSame($left, $this->available($type));
        self::assertNotSame([], $this->storage->places);
        $this->clock->modify('+3 hours');
        $this->purge();
        self::assertCount(\count($left), $this->storage->places);
        self::assertSame([], $this->purge());
    }

    public function testAnErasureTakesTheFilesOfAnObjectThatWasDeletedBefore(): void
    {
        // GIVEN
        $this->upload('kept', 1);
        $this->write('kept', 1);
        $this->delete('kept', false);

        // WHEN
        $this->delete('kept', true);

        // THEN
        self::assertSame([], $this->available('kept'));
    }

    public function testAFileNoObjectNamedInADayIsPurged(): void
    {
        // GIVEN
        $this->upload('plain', 1);
        $this->upload('plain', 2);
        $this->upload('plain', 3);
        $this->write('plain', 3);
        $this->clock->modify('+20 hours');
        $this->upload('plain', 2);
        $this->clock->modify('+4 hours +1 second');

        // WHEN
        $purged = $this->purge();

        // THEN
        self::assertSame(['plain 1 abandoned'], $purged);
        self::assertSame(['plain/' . self::id(2), 'plain/' . self::id(3)], array_keys($this->storage->places));
        self::assertNull($this->files->find($this->type('plain'), new FileId(self::id(1))));
    }

    public function testAStorageThatFailsIsAskedAgainTheNextTime(): void
    {
        // GIVEN
        $this->upload('plain', 1);
        $this->clock->modify('+25 hours');
        $this->storage->failure = new \RuntimeException('The storage is away.');

        // WHEN
        $first = $this->purge();
        $this->storage->failure = null;
        $second = $this->purge();

        // THEN
        self::assertSame([['plain 1 abandoned: The storage is away.'], ['plain 1 abandoned']], [$first, $second]);
        self::assertSame([], $this->storage->places);
    }

    public function testAStorageThatDoesNotAnswerIsNotAskedForEveryFile(): void
    {
        // GIVEN
        foreach (range(1, 5) as $number) {
            $this->upload('plain', $number);
        }

        $this->clock->modify('+25 hours');
        $this->storage->failure = new \RuntimeException('The storage is away.');
        $this->storage->meanwhile = fn() => $this->clock->modify('+20 seconds');

        // THEN
        self::assertCount(3, $this->purge());
    }

    public function testASlowStorageThatWorksIsNotGivenUp(): void
    {
        // GIVEN
        foreach (range(1, 5) as $number) {
            $this->upload('plain', $number);
        }

        $this->clock->modify('+25 hours');
        $this->storage->meanwhile = fn() => $this->clock->modify('+20 seconds');

        // THEN
        self::assertCount(5, $this->purge());
    }

    public function testBytesThatAreStillOnTheirWayDoNotComeBackAfterAPurge(): void
    {
        // GIVEN
        $purged = null;
        $this->storage->meanwhile = function () use (&$purged): void {
            $this->storage->meanwhile = null;
            // The same file, sent a second time, is faster.
            $this->upload('plain', 1);
            $this->write('plain', 1);
            $this->delete('plain', true);
            $this->clock->modify('+1 hour');
            $purged = $this->purge();
        };

        // WHEN
        try {
            $this->upload('plain', 1);
            self::fail('The file was stored.');
        } catch (FileIsRemoved) {
        }

        // THEN
        self::assertSame([], $purged);
        $this->clock->modify('+2 hours');
        self::assertSame(['plain 1'], $this->purge());
        self::assertSame([], $this->storage->places);
    }

    public function testManyFilesAreAllPurged(): void
    {
        // GIVEN
        for ($number = 1; $number <= 501; ++$number) {
            $this->upload('plain', $number);
        }

        $this->clock->modify('+25 hours');

        // THEN
        self::assertCount(501, $this->purge());
        self::assertSame([], $this->storage->places);
    }

    public function testAFileThatCannotBeRemovedIsTriedOnceInARun(): void
    {
        // GIVEN
        for ($number = 1; $number <= 501; ++$number) {
            $this->upload('plain', $number);
        }

        $this->clock->modify('+25 hours');
        $this->storage->failure = new \RuntimeException('Not allowed.');

        // THEN
        self::assertCount(501, $this->purge());
    }

    public function testAPurgeThatIsBehindAnotherLeavesTheNewFileUnderTheId(): void
    {
        // GIVEN
        $this->upload('plain', 1);
        $this->clock->modify('+25 hours');
        $transaction = new class (function (): void {
            $this->purge();
            $this->upload('plain', 1);
        }) implements WriteTransaction {
            private int $runs = 0;

            /** @param \Closure(): void $beforeTheSecond */
            public function __construct(private readonly \Closure $beforeTheSecond) {}

            public function run(callable $work, ?TypeName $type = null): mixed
            {
                if (++$this->runs === 2) {
                    ($this->beforeTheSecond)();
                }

                return $work();
            }
        };

        // WHEN
        $purged = iterator_to_array(new PurgeFiles($this->typesWithFiles(), $transaction, $this->files, $this->storage, $this->clock)(), false);

        // THEN
        self::assertSame([], $purged);
        self::assertSame(['plain/' . self::id(1)], array_keys($this->storage->places));
        self::assertTrue($this->files->find($this->type('plain'), new FileId(self::id(1)))?->isStored());
    }

    public function testTheFilesOfEveryTypeAreLookedAfter(): void
    {
        // GIVEN
        $names = [];

        for ($number = 1; $number <= 101; ++$number) {
            $names[] = $name = \sprintf('t%03d', $number);
            $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document(['name' => $name, 'fields' => [self::field(['name' => 'scan', 'kind' => 'file'])]])), $this->clock->now());
            $type->activate();
            $this->types->save($type);
        }

        // WHEN
        $found = array_map(static fn(Type $type): string => $type->definition->name->value, iterator_to_array(new TypesWithFiles(new ActiveTypes(new InMemoryCatalogue($names), new GetType($this->types))), false));

        // THEN
        self::assertSame($names, $found);
    }

    public function testAFileIsNotTakenUpAgainOnceItIsRemoved(): void
    {
        // GIVEN
        $this->upload('plain', 1);
        $this->write('plain', 1);
        $this->delete('plain', false);

        // THEN
        $this->expectException(FileIsRemoved::class);

        // WHEN
        $this->upload('plain', 1);
    }

    public function testAnUploadThatEndsAfterItsFileIsForgottenIsRefused(): void
    {
        // GIVEN
        $this->storage->meanwhile = function (): void {
            $this->storage->meanwhile = null;
            $this->files->delete($this->type('plain'), new FileId(self::id(1)));
        };

        try {
            // WHEN
            $this->upload('plain', 1);
            self::fail('The file was stored.');
        } catch (FileIsRemoved) {
            // THEN
            self::assertNull($this->files->find($this->type('plain'), new FileId(self::id(1))));
        }
    }

    public function testTheCheckFindsWhatDoesNotFitTogether(): void
    {
        // GIVEN
        $this->upload('plain', 1);
        $this->write('plain', 1);
        $this->upload('kept', 2);
        $this->write('kept', 2);
        unset($this->storage->places['kept/' . self::id(2)]);
        $old = new \DateTimeImmutable('2026-12-29');

        foreach (['plain/' . self::id(8) => 'plain', 'other/' . self::id(9) => 'other', 'plain/notes.txt' => null, 'note/' . self::id(7) => 'note'] as $path => $type) {
            $this->storage->places[$path] = new StoragePlace($path, $old, $type === null ? null : new TypeName($type), $type === null ? null : new FileId(substr($path, -36)));
        }

        $this->storage->places['fresh.part'] = new StoragePlace('fresh.part', $this->clock->now(), null, null);
        $this->storage->places['plain/' . self::id(6)] = new StoragePlace('plain/' . self::id(6), $this->clock->now(), new TypeName('plain'), new FileId(self::id(6)));

        // THEN
        self::assertSame([
            'BytesWithoutRow plain/notes.txt', 'BytesMissing kept/' . self::id(2),
            'BytesWithoutRow plain/' . self::id(8), 'BytesWithoutRow other/' . self::id(9), 'BytesWithoutRow note/' . self::id(7),
        ], $this->check());
    }

    public function testTheCheckNoticesThatNobodyPurges(): void
    {
        // GIVEN
        $this->upload('plain', 1);
        $this->write('plain', 1);
        $this->delete('plain', false);
        $this->upload('plain', 2);
        $findings = [$this->check()];

        // WHEN
        foreach (['+1 day', '+1 second', '+1 day'] as $time) {
            $this->clock->modify($time);
            $findings[] = $this->check();
        }

        // THEN
        $unclaimed = 'Unclaimed plain/' . self::id(2);
        self::assertSame([[$unclaimed], [$unclaimed], ['RemovalOverdue plain/' . self::id(1), $unclaimed], ['RemovalOverdue plain/' . self::id(1), 'RemovalOverdue plain/' . self::id(2)]], $findings);
    }

    public function testTheCheckReadsEveryPage(): void
    {
        // GIVEN
        for ($number = 1; $number <= 1001; ++$number) {
            $this->upload('plain', $number);
        }

        // THEN
        self::assertCount(1001, $this->check());
    }

    /** @return list<string> */
    private function purge(): array
    {
        $purge = new PurgeFiles($this->typesWithFiles(), new ImmediateTransaction(), $this->files, $this->storage, $this->clock);

        return array_map(
            static fn(PurgedFile $one): string => $one->type->value . ' ' . (int) substr($one->file->id->value, -12) . ($one->isAbandoned() ? ' abandoned' : '') . ($one->failure === null ? '' : ': ' . $one->failure->getMessage()),
            iterator_to_array($purge(), false),
        );
    }

    /** @return list<string> */
    private function check(): array
    {
        return array_map(static fn(FileFinding $finding): string => $finding->problem->name . ' ' . $finding->path, iterator_to_array(new CheckFiles($this->typesWithFiles(), $this->files, $this->storage, $this->clock)(), false));
    }

    private function typesWithFiles(): TypesWithFiles
    {
        return new TypesWithFiles(new ActiveTypes(new InMemoryCatalogue(['kept', 'note', 'plain']), new GetType($this->types)));
    }

    /** @return list<int> the files that can be downloaded */
    private function available(string $type): array
    {
        $download = new DownloadFile(new VisibleTypes(new GetType($this->types)), $this->objects, $this->files, $this->storage);

        return array_values(array_filter([1, 2], static function (int $number) use ($download, $type): bool {
            try {
                $download(Readers::ofAll($type), new TypeName($type), new FileId(self::id($number)));

                return true;
            } catch (\RuntimeException|FileIsRemoved) {
                return false;
            }
        }));
    }

    private function upload(string $type, int $number): void
    {
        new UploadFile(new GetType($this->types), new ImmediateTransaction(), $this->files, $this->storage, new PathInspector(), $this->clock)(
            new TypeName($type),
            new FileId(self::id($number)),
            'scan',
            new FileUpload(new FileName('a.txt'), new MediaType('text/plain'), new LocalFile('content')),
            new CallerIdentity('anna'),
        );
    }

    private function write(string $type, int $file): void
    {
        new WriteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects->saving($this->files), $this->clock)(
            new TypeName($type),
            new ObjectId(self::id(1)),
            new ObjectDocument(\sprintf('{"scan": "%s"}', self::id($file))),
            new CallerIdentity('anna'),
        );
    }

    private function delete(string $type, bool $erase): void
    {
        new DeleteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects, new NoFormerOwners(), $this->files, $this->clock)(new TypeName($type), new ObjectId(self::id(1)), $erase, new CallerIdentity('anna'));
    }

    private function type(string $name): Type
    {
        return $this->types->find(new TypeName($name)) ?? self::fail('There is no such type.');
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }
}
