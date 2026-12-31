<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleType;
use App\Application\Files\CheckFiles;
use App\Application\Files\FileFinding;
use App\Application\Files\FileUpload;
use App\Application\Files\LocalFile;
use App\Application\Files\PurgedFile;
use App\Application\Files\PurgeFiles;
use App\Application\Files\TypesWithFiles;
use App\Application\Files\UploadFile;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Types\ActiveTypes;
use App\Application\Types\GetType;
use App\Domain\Files\Exception\FileIsRemoved;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\StoredFile;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalFileReader;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Infrastructure\Persistence\DbalTypeCatalogue;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use App\Infrastructure\Storage\FilesystemFactory;
use App\Infrastructure\Storage\FinfoContentInspector;
use App\Infrastructure\Storage\FlysystemFileStorage;
use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

final class FilesGoingAwayTest extends ObjectsConformanceTestCase
{
    private Filesystem $directory;

    private HookedStorage $storage;

    private Connection $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = FilesystemFactory::create('file://' . sys_get_temp_dir() . '/files-going-away-' . getmypid());
        $this->storage = new HookedStorage(new FlysystemFileStorage($this->directory));
        $this->other = $this->otherConnection();
        $this->define('note', [['name' => 'scan', 'kind' => 'file']], erasable: true);
    }

    protected function tearDown(): void
    {
        $this->directory->deleteDirectory('');
        $this->other->close();
        parent::tearDown();
    }

    public function testAReplacedFileOfATypeWithoutRevisionsGoes(): void
    {
        // GIVEN
        $this->upload('note', 1);
        $this->upload('note', 2);
        $this->nameFile('note', 7, 1);

        // WHEN
        $this->nameFile('note', 7, 2);

        // THEN
        self::assertSame([1], $this->purge());
        self::assertSame(['note/' . self::id(2)], $this->stored());
        $this->assertNothingIsLeftOver();
    }

    /** @param list<int> $left */
    #[TestWith([false, [1, 2, 3]])]
    #[TestWith([true, []])]
    public function testAnErasureTakesTheFilesOfEveryRevisionAndOfWhatGoesWithIt(bool $erase, array $left): void
    {
        // GIVEN
        $this->define('contract', [['name' => 'scan', 'kind' => 'file']], versioned: true, erasable: true);
        $this->define('annex', [['name' => 'scan', 'kind' => 'file'], ['name' => 'contract', 'kind' => 'reference', 'to' => 'contract', 'on_delete' => 'cascade', 'required' => true]], versioned: true, erasable: true);

        foreach (['contract' => [1, 2, 4], 'annex' => [3]] as $type => $numbers) {
            foreach ($numbers as $number) {
                $this->upload($type, $number);
            }
        }

        $this->nameFile('contract', 7, 1);
        $this->nameFile('contract', 7, 2);
        $this->nameFile('contract', 8, 4);
        $this->write($this->connection, 'annex', 9, \sprintf('{"scan": "%s", "contract": "%s"}', self::id(3), self::id(7)));

        // WHEN
        $this->delete($this->connection, 'contract', 7, $erase);
        $this->purge();

        // THEN
        $expected = array_map(static fn(int $number): string => ($number === 3 ? 'annex/' : 'contract/') . self::id($number), [...$left, 4]);
        sort($expected);
        self::assertSame($expected, $this->stored());
        $this->assertNothingIsLeftOver();
    }

    /** @param list<int> $bytes */
    #[TestWith([true, [1]])]
    #[TestWith([false, []])]
    public function testAPurgeThatIsKilledIsFinishedByTheNextOne(bool $before, array $bytes): void
    {
        // GIVEN
        $this->upload('note', 1);
        $kill = static fn(): never => throw new \Error('Killed.');
        [$this->storage->before, $this->storage->after] = $before ? [$kill, null] : [null, $kill];
        $killed = false;

        // WHEN
        try {
            $this->purge('+2 days');
        } catch (\Error) {
            $killed = true;
        }

        $this->storage->before = $this->storage->after = null;

        // THEN
        self::assertTrue($killed);
        self::assertSame(array_map(static fn(int $number): string => 'note/' . self::id($number), $bytes), $this->stored());
        self::assertTrue($this->file('note', 1)?->isRemoved());
        self::assertSame([1], $this->purge('+2 days'));
        self::assertNull($this->file('note', 1));
        $this->assertNothingIsLeftOver();
    }

    public function testAWriteThatNamesAFileWhileItsBytesGoDoesNotGetIt(): void
    {
        // GIVEN
        $this->upload('note', 1);
        $met = null;
        $this->storage->before = function () use (&$met): void {
            $met = $this->refusal(fn(): bool => $this->write($this->other, 'note', 7, \sprintf('{"scan": "%s"}', self::id(1))));
        };

        // WHEN
        $purged = $this->purge('+2 days');

        // THEN
        self::assertSame([[1], WriteInterrupted::class], [$purged, $met]);
        self::assertSame(ObjectNotValid::class, $this->refusal(fn() => $this->nameFile('note', 7, 1)));
        $this->assertNothingIsLeftOver();
    }

    public function testAPurgeThatMeetsAWriteLeavesItTheFile(): void
    {
        // GIVEN
        $this->upload('note', 1);
        $purged = null;
        $types = new DbalTypeRepository($this->other, new TypeDefinitionParser());

        // WHEN
        $this->other->transactional(function () use (&$purged, $types): void {
            // The write has the file and is not finished.
            $files = new DbalFileRepository($this->other);
            $file = $files->find($types->find(new TypeName('note')) ?? self::fail('There is no such type.'), new FileId(self::id(1)));
            self::assertNotNull($file);
            $this->other->executeStatement('UPDATE data_note_files SET name = name');
            $purged = $this->purge('+2 days');
        });
        $this->nameFile('note', 7, 1);

        // THEN
        self::assertSame([], $purged);
        self::assertSame([], $this->purge('+2 days'));
        self::assertSame(['note/' . self::id(1)], $this->stored());
        $this->assertNothingIsLeftOver();
    }

    public function testAnUploadCannotBringBackBytesThatAreGoing(): void
    {
        // GIVEN
        $this->upload('note', 1);
        $met = null;
        $this->storage->before = function () use (&$met): void {
            $met = $this->refusal(fn() => $this->upload('note', 1, $this->other));
        };

        // WHEN
        $this->purge('+2 days');
        $again = $this->refusal(fn() => $this->upload('note', 1));

        // THEN
        self::assertSame([WriteInterrupted::class, null], [$met, $again]);
        $this->nameFile('note', 7, 1);
        self::assertSame(['note/' . self::id(1)], $this->stored());
        $this->assertNothingIsLeftOver();
    }

    public function testAFileThatIsRemovedAndNotPurgedYetCannotBeUploadedAgain(): void
    {
        // GIVEN
        $this->upload('note', 1);
        $this->nameFile('note', 7, 1);
        $this->delete($this->connection, 'note', 7);

        // THEN
        self::assertSame(FileIsRemoved::class, $this->refusal(fn() => $this->upload('note', 1)));
    }

    public function testThePurgeIsReadInPagesOfBothKinds(): void
    {
        // GIVEN
        foreach (range(1, 6) as $number) {
            $this->upload('note', $number);
        }

        foreach ([2, 5] as $number) {
            $this->nameFile('note', $number, $number);
            $this->delete($this->connection, 'note', $number);
        }

        $this->nameFile('note', 3, 3);
        $files = new DbalFileRepository($this->connection);
        $type = $this->type('note');
        $pages = [];

        // WHEN
        foreach (['2026-12-29 11:00:01', '2026-12-29 11:00:00'] as $before) {
            $after = null;

            do {
                $page = iterator_to_array($files->toRemove($type, new \DateTimeImmutable($before), $after, 2), false);
                $pages[] = array_map(self::number(...), $page);
                $after = array_last($page);
            } while ($page !== []);
        }

        // THEN
        self::assertSame([[1, 2], [4, 5], [6], [], [2, 5], []], $pages);
    }

    private function assertNothingIsLeftOver(): void
    {
        $check = new CheckFiles($this->typesWithFiles(), new DbalFileReader($this->connection, new ObjectQueryCompiler($this->connection)), $this->storage, new MockClock('+3 days'));
        $findings = array_map(static fn(FileFinding $finding): string => $finding->problem->name . ' ' . $finding->path, iterator_to_array($check(), false));
        self::assertSame([], array_values(array_filter($findings, static fn(string $finding): bool => !str_starts_with($finding, 'Unclaimed'))));
        self::assertSame(\count($this->stored()), $this->rows());
    }

    private function rows(): int
    {
        $rows = 0;

        foreach ($this->typesWithFiles() as $type) {
            $rows += \count(new DbalFileReader($this->connection, new ObjectQueryCompiler($this->connection))->page($type, null, 1000));
        }

        return $rows;
    }

    /** @return list<int> the files that are gone */
    private function purge(string $later = '+3 hours'): array
    {
        $purge = new PurgeFiles($this->typesWithFiles(), new DbalWriteTransaction($this->connection, 1), new DbalFileRepository($this->connection), $this->storage, new MockClock(new \DateTimeImmutable('2026-12-29 11:00:00')->modify($later)));

        return array_values(array_map(
            static fn(PurgedFile $purged): int => self::number($purged->file->id),
            array_filter(iterator_to_array($purge(), false), static fn(PurgedFile $purged): bool => $purged->failure === null),
        ));
    }

    private function typesWithFiles(): TypesWithFiles
    {
        return new TypesWithFiles(new ActiveTypes(new DbalTypeCatalogue($this->connection), $this->getType($this->connection)));
    }

    private function getType(Connection $connection): GetType
    {
        return new GetType(new DbalTypeRepository($connection, new TypeDefinitionParser()));
    }

    /** @return list<string> */
    private function stored(): array
    {
        $paths = [];

        foreach ($this->storage->places() as $place) {
            $paths[] = $place->path;
        }

        sort($paths);

        return $paths;
    }

    private function upload(string $type, int $number, ?Connection $connection = null): void
    {
        $connection ??= $this->connection;
        $path = tempnam(sys_get_temp_dir(), 'file');
        self::assertIsString($path);
        file_put_contents($path, 'content');

        try {
            new UploadFile($this->getType($connection), new DbalWriteTransaction($connection, 1), new DbalFileRepository($connection), $this->storage, new FinfoContentInspector(), new MockClock('2026-12-29 11:00:00'))(
                new TypeName($type),
                new FileId(self::id($number)),
                'scan',
                new FileUpload(new FileName('a.txt'), new MediaType('text/plain'), new LocalFile($path)),
                new CallerIdentity('anna'),
            );
        } finally {
            unlink($path);
        }
    }

    private function nameFile(string $type, int $object, int $file): void
    {
        $this->write($this->connection, $type, $object, \sprintf('{"scan": "%s"}', self::id($file)));
    }

    private function type(string $name): Type
    {
        return $this->getType($this->connection)(new TypeName($name));
    }

    private function file(string $type, int $number): ?StoredFile
    {
        return new DbalFileReader($this->connection, new ObjectQueryCompiler($this->connection))->find(VisibleType::everything($this->type($type)), new FileId(self::id($number)));
    }

    /**
     * @param \Closure(): mixed $work
     *
     * @return class-string<\Throwable>|null
     */
    private function refusal(\Closure $work): ?string
    {
        try {
            $work();
        } catch (WriteInterrupted|ObjectNotValid|FileIsRemoved $refusal) {
            return $refusal::class;
        }

        return null;
    }

    private static function number(FileId $id): int
    {
        return (int) substr($id->value, -12);
    }
}
