<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ObjectPage;
use App\Application\PageSize;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\StoredFile;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalFileReader;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use Doctrine\DBAL\DriverManager;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

final class FilesOfObjectsTest extends ObjectsConformanceTestCase
{
    private Type $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->type = $this->define('contract', [
            ['name' => 'scan', 'kind' => 'file'],
            ['name' => 'pages', 'kind' => 'list', 'of' => ['kind' => 'file']],
        ], versioned: true);
    }

    public function testAFileStaysWithItsObjectWhateverHappensToTheContent(): void
    {
        // GIVEN
        $this->file(1, 'scan');
        $this->file(2, 'pages');
        $this->file(3, 'pages');
        $this->write($this->connection, 'contract', 7, self::json(scan: 1, pages: [2, 3]));

        // WHEN
        $this->write($this->connection, 'contract', 7, self::json(pages: [3]));
        $this->delete($this->connection, 'contract', 7);
        $this->restore('contract', 7, 1, 'anna', '15:00:00');

        // THEN
        self::assertSame([7, 7, 7], array_map($this->ownerOf(...), [1, 2, 3]));
    }

    public function testAFileOfAnotherObjectIsRefused(): void
    {
        // GIVEN
        $this->file(1, 'scan');
        $this->write($this->connection, 'contract', 7, self::json(scan: 1));

        // THEN
        self::assertSame(['/scan object.file_of_another_object'], $this->refusal(8, self::json(scan: 1)));
        self::assertSame(7, $this->ownerOf(1));
        self::assertSame(1, (int) self::text($this->connection->fetchOne('SELECT COUNT(*) FROM data_contract_objects')));
    }

    /** One of two that want it at the same time waits, and does not get it. */
    public function testOfTwoObjectsThatNameAFileAtOnceOneGetsIt(): void
    {
        // GIVEN
        $this->file(1, 'scan');
        $other = $this->otherConnection();
        $other->beginTransaction();
        $files = new DbalFileRepository($other);
        $files->findAll($this->type, new FileIds(new FileId(self::id(1))));
        $other->executeStatement('UPDATE data_contract_files SET state = state WHERE 1 = 0');
        $waited = false;

        // WHEN
        try {
            $this->write($this->connection, 'contract', 8, self::json(scan: 1));
        } catch (WriteInterrupted) {
            $waited = true;
        }

        $other->rollBack();
        $other->close();
        $this->write($this->connection, 'contract', 7, self::json(scan: 1));

        // THEN
        self::assertTrue($waited);
        self::assertSame(7, $this->ownerOf(1));
        self::assertSame(['/scan object.file_of_another_object'], $this->refusal(8, self::json(scan: 1)));
    }

    public function testManyFilesAreFoundAndGivenInParts(): void
    {
        // GIVEN
        $this->write($this->connection, 'contract', 7, '{}');
        $this->connection->beginTransaction();

        foreach ([1, 10_001] as $number) {
            $this->file($number, 'pages');
        }

        $this->connection->commit();
        $files = new DbalFileRepository($this->connection);
        $ids = new FileIds(...array_map(static fn(int $number): FileId => new FileId(self::id($number)), range(1, 10_001)));

        // WHEN
        $found = $files->findAll($this->type, $ids);
        $files->give($this->type, $ids, new ObjectId(self::id(7)));

        // THEN
        self::assertSame([true, false, true], array_map(static fn(int $number): bool => $found->of(new FileId(self::id($number))) !== null, [1, 2, 10_001]));
        self::assertSame([7, 7], array_map($this->ownerOf(...), [1, 10_001]));
    }

    public function testWhatIsKnownAboutTheFilesOfAPageIsOneMoreQuery(): void
    {
        // GIVEN
        foreach (range(1, 3) as $number) {
            $this->file($number, 'scan');
            $this->file($number + 10, 'pages');
            $this->write($this->connection, 'contract', $number, self::json(scan: $number, pages: [$number + 10]));
        }

        // WHEN
        [, $withoutFacts] = $this->pageOf('scan,pages');
        [$page, $withFacts] = $this->pageOf('scan{name,size},pages{sha256}');

        // THEN
        self::assertSame($withoutFacts + 1, $withFacts);
        $found = [];

        foreach ($page->objects as $number => $object) {
            $found[] = [
                $object->factsAt(JsonPointer::fromString('/scan'), new FileId(self::id($number + 1))),
                $object->factsAt(JsonPointer::fromString('/pages/0'), new FileId(self::id($number + 11))),
            ];
        }

        self::assertSame(array_fill(0, 3, [['name' => 'a.pdf', 'size' => 3], ['sha256' => str_repeat('a', 64)]]), $found);
    }

    /** @return array{ObjectPage, int} the page, and how many queries it took */
    private function pageOf(string $select): array
    {
        $connection = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());
        $page = $this->listObjects(self::reader($connection))($this->everybody(), new TypeName('contract'), new ListParameters($select, '', '', '', new PageSize(3)));
        $reads = $connection->reads;
        $connection->close();

        return [$page, $reads];
    }

    private function file(int $number, string $field): void
    {
        $facts = new FileFacts(new FileName('a.pdf'), new MediaType('application/pdf'), new FileSize(3), new FileHash(str_repeat('a', 64)));
        $file = StoredFile::upload(new FileId(self::id($number)), new FieldPath($field), $facts, new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-31')));
        $file->complete();
        new DbalFileRepository($this->connection)->add($this->type, $file);
    }

    private function ownerOf(int $file): ?int
    {
        $object = new DbalFileReader($this->connection, new ObjectQueryCompiler($this->connection))->find(VisibleType::everything($this->type), new FileId(self::id($file)))?->object;

        return $object === null ? null : (int) substr($object->value, -12);
    }

    /** @return list<string> */
    private function refusal(int $number, string $json): array
    {
        try {
            $this->write($this->connection, 'contract', $number, $json);
        } catch (ObjectNotValid $refusal) {
            return array_map(static fn(MappingError $finding): string => $finding->pointer->toString() . ' ' . $finding->code, $refusal->findings->errors);
        }

        return [];
    }

    /** @param list<int> $pages */
    private static function json(?int $scan = null, array $pages = []): string
    {
        return json_encode(array_filter(['scan' => $scan === null ? null : self::id($scan), 'pages' => array_map(self::id(...), $pages)], static fn(mixed $value): bool => $value !== null && $value !== []), \JSON_THROW_ON_ERROR);
    }

    private static function text(mixed $value): string
    {
        self::assertIsScalar($value);

        return (string) $value;
    }
}
