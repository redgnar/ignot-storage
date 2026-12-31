<?php

declare(strict_types=1);

namespace App\Tests\Application\Files;

use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Files\DownloadFile;
use App\Application\Files\Exception\FileNotFound;
use App\Application\Files\LocalFile;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\WriteObject;
use App\Application\Types\GetType;
use App\Domain\Access\FileScope;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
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
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Files\Fake\InMemoryFiles;
use App\Tests\Application\Files\Fake\InMemoryStorage;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

final class FilesOfObjectsTest extends DefinitionTestCase
{
    private InMemoryTypes $types;

    private InMemoryFiles $files;

    private InMemoryStorage $storage;

    private InMemoryObjects $objects;

    private Type $type;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->files = new InMemoryFiles();
        $this->storage = new InMemoryStorage();
        $this->objects = new InMemoryObjects();
        $this->type = Type::define($this->types->nextId(), self::parse([
            self::field(['name' => 'scan', 'kind' => 'file']),
            self::field(['name' => 'pages', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'file']]),
            self::field(['name' => 'same', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'reference', 'to' => 'customer']]),
        ]), new \DateTimeImmutable('2026-12-31'));
        $this->type->activate();
        $this->types->save($this->type);
    }

    public function testAnObjectGetsTheFilesItNames(): void
    {
        // GIVEN
        $this->file(1, 'scan');
        $this->file(2, 'pages');
        $this->file(3, 'pages');

        // WHEN
        $this->write(1, ['scan' => self::id(1), 'pages' => [self::id(2), self::id(2)]]);

        // THEN
        self::assertSame([self::id(1), self::id(1), null], array_map(fn(int $number): ?string => $this->files->find($this->type, new FileId(self::id($number)))?->object?->value, [1, 2, 3]));
    }

    public function testEveryFileItCannotHaveIsNamedAndNothingIsWritten(): void
    {
        // GIVEN
        $this->file(1, 'scan');
        $this->file(2, 'pages');
        $this->file(3, 'pages', stored: false);
        $this->file(4, 'pages');
        $this->write(9, ['pages' => [self::id(4)]]);

        try {
            // WHEN
            $this->write(1, ['scan' => self::id(2), 'pages' => [self::id(1), self::id(2), self::id(3), self::id(4), self::id(5)], 'same' => [self::id(8)]]);
            self::fail('The object was accepted.');
        } catch (ObjectNotValid $refusal) {
            // THEN
            self::assertSame(
                ['/same/0 object.no_such_target', '/scan object.file_of_another_field', '/pages/0 object.file_of_another_field', '/pages/2 object.no_such_file', '/pages/3 object.file_of_another_object', '/pages/4 object.no_such_file'],
                array_map(static fn(MappingError $finding): string => $finding->pointer->toString() . ' ' . $finding->code, $refusal->findings->errors),
            );
            self::assertSame(['create customer 1'], $this->objects->changes);
            self::assertNull($this->files->find($this->type, new FileId(self::id(2)))?->object);
        }
    }

    public function testNotEveryFindingIsNamed(): void
    {
        // GIVEN
        $missing = array_fill(0, 1000, self::id(5));

        try {
            // WHEN
            $this->write(1, ['pages' => $missing, 'same' => $missing]);
            self::fail('The object was accepted.');
        } catch (ObjectNotValid $refusal) {
            // THEN
            self::assertCount(1000, $refusal->findings);
        }
    }

    public function testOnlyAFileOfAnObjectIsGivenOut(): void
    {
        // GIVEN
        $this->file(1, 'scan');
        $this->file(2, 'scan');
        $this->write(1, ['scan' => self::id(1)]);
        $download = new DownloadFile(new VisibleTypes(new GetType($this->types)), $this->objects, $this->files, $this->storage);

        // WHEN
        $file = $download(Readers::ofAll('customer'), new TypeName('customer'), new FileId(self::id(1)));

        // THEN
        self::assertSame(['a.pdf', 'bytes of 1'], [$file->facts->name->value, stream_get_contents($file->open()->stream)]);

        foreach ([2, 3] as $number) {
            try {
                $download(Readers::ofAll('customer'), new TypeName('customer'), new FileId(self::id($number)));
                self::fail('The file was given out.');
            } catch (FileNotFound $refusal) {
                self::assertSame(\sprintf('No object of the type "customer" has a file "%s".', self::id($number)), $refusal->getMessage());
            }
        }
    }

    /** @param list<int> $opened */
    #[TestWith(['scan', 1, [1]])]
    #[TestWith(['scan', 2, []])]
    #[TestWith(['pages', 1, []])]
    #[TestWith(['nothing', 1, []])]
    public function testATokenForOneFileOpensTheOneItsObjectHasNow(string $field, int $object, array $opened): void
    {
        // GIVEN
        foreach ([[1, 'scan'], [2, 'pages'], [3, 'scan'], [4, 'scan']] as [$number, $of]) {
            $this->file($number, $of);
        }

        $this->write(1, ['scan' => self::id(4)]);
        $this->write(1, ['scan' => self::id(1), 'pages' => [self::id(2)]]);
        $this->write(3, ['scan' => self::id(3)]);
        $scope = new FileScope(new TypeName('customer'), new ObjectId(self::id($object)), new FieldPath($field));

        // THEN
        self::assertSame($opened, $this->opened(Readers::with(['customer' => []], only: $scope)));
        self::assertSame([], $this->opened(Readers::with(['customer' => \sprintf("same == '%s'", self::id(9))], only: $scope)));
    }

    public function testATokenForAFileOfAnotherTypeOpensNothing(): void
    {
        // GIVEN
        $this->file(1, 'scan');
        $this->write(1, ['scan' => self::id(1)]);

        // THEN
        self::assertSame([], $this->opened(Readers::with(['customer' => [], 'other' => []], only: new FileScope(new TypeName('other'), new ObjectId(self::id(1)), new FieldPath('scan')))));
        self::assertSame([1], $this->opened(Readers::ofAll('customer')));
    }

    public function testAFileOfAnObjectThatIsNotVisibleIsNotThere(): void
    {
        // GIVEN
        $this->file(1, 'scan');
        $this->file(2, 'scan');
        $this->write(1, ['scan' => self::id(1), 'same' => []]);
        $this->write(2, ['scan' => self::id(2)]);
        $this->write(2, ['scan' => self::id(2), 'same' => [self::id(1)]]);

        // THEN
        self::assertSame([2], $this->opened(Readers::with(['customer' => \sprintf("same == '%s'", self::id(1))])));
    }

    /** @return list<int> which of the first four files */
    private function opened(Reader $reader): array
    {
        $download = new DownloadFile(new VisibleTypes(new GetType($this->types)), $this->objects, $this->files, $this->storage);

        return array_values(array_filter([1, 2, 3, 4], static function (int $number) use ($download, $reader): bool {
            try {
                return $download($reader, new TypeName('customer'), new FileId(self::id($number)))->facts->name->value === 'a.pdf';
            } catch (FileNotFound) {
                return false;
            }
        }));
    }

    private function file(int $number, string $field, bool $stored = true): void
    {
        $facts = new FileFacts(new FileName('a.pdf'), new MediaType('application/pdf'), new FileSize(3), new FileHash(str_repeat('a', 64)));
        $file = StoredFile::upload(new FileId(self::id($number)), new FieldPath($field), $facts, new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-31')));

        if ($stored) {
            $file->complete();
            $this->storage->put(new TypeName('customer'), $file->id, new LocalFile('bytes of ' . $number));
        }

        $this->files->add($this->type, $file);
    }

    /** @param array<string, mixed> $content */
    private function write(int $number, array $content): void
    {
        new WriteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects->saving($this->files), new MockClock())(
            new TypeName('customer'),
            new ObjectId(self::id($number)),
            new ObjectDocument(json_encode($content, \JSON_THROW_ON_ERROR)),
            new CallerIdentity('anna'),
        );
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }
}
