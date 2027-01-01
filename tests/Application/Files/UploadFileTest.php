<?php

declare(strict_types=1);

namespace App\Tests\Application\Files;

use App\Application\Files\FileUpload;
use App\Application\Files\InspectedContent;
use App\Application\Files\LocalFile;
use App\Application\Files\Port\ContentInspector;
use App\Application\Files\UploadFile;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\QueryFinding;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Files\Exception\FileIdTaken;
use App\Domain\Files\Exception\FileNotAccepted;
use App\Domain\Files\Exception\FileTooLarge;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\StoredFile;
use App\Domain\Migrations\MigrationId;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Tests\Application\Files\Fake\InMemoryFiles;
use App\Tests\Application\Files\Fake\InMemoryStorage;
use App\Tests\Application\Files\Fake\PathInspector;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

final class UploadFileTest extends DefinitionTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private InMemoryFiles $files;

    private InMemoryStorage $storage;

    private Type $type;

    private UploadFile $uploadFile;

    protected function setUp(): void
    {
        $types = new InMemoryTypes();
        $this->files = new InMemoryFiles();
        $this->storage = new InMemoryStorage();
        $this->type = Type::define($types->nextId(), self::parse([
            self::field(['name' => 'title']),
            self::field(['name' => 'scan', 'kind' => 'file', 'max_size' => 10]),
            self::field(['name' => 'cover', 'kind' => 'structure', 'fields' => [self::field(['name' => 'photo', 'kind' => 'file'])]]),
            self::field(['name' => 'pages', 'kind' => 'list', 'of' => ['kind' => 'file', 'media_types' => ['image/png']]]),
        ]), new \DateTimeImmutable('2026-12-30'));
        $this->type->activate();
        $types->save($this->type);
        $this->uploadFile = new UploadFile(new GetType($types), new ImmediateTransaction(), $this->files, $this->storage, new PathInspector(), new MockClock('2026-12-30 12:00:00'));
    }

    public function testAFileIsStoredWithWhatIsKnownAboutIt(): void
    {
        // WHEN
        $new = $this->upload('content');

        // THEN
        self::assertTrue($new);
        self::assertSame(['customer/' . self::ID . ' content'], $this->storage->puts);
        $file = $this->stored();
        self::assertTrue($file->isStored());
        self::assertSame(['scan', 'a.txt', 'text/plain', 7, hash('sha256', 'content')], [$file->field->value, $file->facts->name->value, $file->facts->mediaType->value, $file->facts->size->value, $file->facts->hash->value]);
        self::assertSame(['anna', '12:00'], [$file->uploaded->by->value, $file->uploaded->at->format('H:i')]);
    }

    public function testTheSameFileIsStoredOnce(): void
    {
        // GIVEN
        $this->upload('content');

        // WHEN
        $new = $this->upload('content');

        // THEN
        self::assertFalse($new);
        self::assertCount(1, $this->storage->puts);
    }

    public function testBytesTheStorageLostComeBackWithTheSameFile(): void
    {
        // GIVEN
        $this->upload('content');
        $this->storage->remove(new TypeName('customer'), new FileId(self::ID));

        // WHEN
        $new = $this->upload('content');

        // THEN
        self::assertFalse($new);
        self::assertTrue($this->storage->has(new TypeName('customer'), new FileId(self::ID)));
    }

    public function testLostBytesDoNotComeBackUnderAnIdThatWasUsedAgain(): void
    {
        // GIVEN
        $this->upload('content');
        $this->storage->remove(new TypeName('customer'), new FileId(self::ID));
        $this->storage->afterLooking = function (): void {
            $this->storage->afterLooking = null;
            $this->files->delete($this->type, new FileId(self::ID));
            $this->upload('other');
        };

        try {
            // WHEN
            $this->upload('content');
            self::fail('The file was accepted.');
        } catch (FileIdTaken) {
            // THEN
            self::assertSame(['customer/' . self::ID . ' content', 'customer/' . self::ID . ' other'], $this->storage->puts);
        }
    }

    public function testAnotherFileUnderTheSameIdIsRefusedAndTouchesNothing(): void
    {
        // GIVEN
        $this->upload('content');

        try {
            // WHEN
            $this->upload('other');
            self::fail('The file was accepted.');
        } catch (FileIdTaken) {
            // THEN
            self::assertCount(1, $this->storage->puts);
            self::assertSame(7, $this->stored()->facts->size->value);
        }
    }

    public function testAnUploadThatBrokeOffIsFinishedByRepeatingIt(): void
    {
        // GIVEN
        $this->storage->failure = new \RuntimeException('The storage is away.');

        try {
            $this->upload('content');
            self::fail('The file was stored.');
        } catch (\RuntimeException $failure) {
            self::assertSame('The storage is away.', $failure->getMessage());
        }

        $before = $this->stored()->isStored();
        $this->storage->failure = null;

        // WHEN
        $new = $this->upload('content');

        // THEN
        self::assertSame([false, true, true], [$before, $new, $this->stored()->isStored()]);
        self::assertCount(1, $this->storage->puts);
    }

    #[TestWith(['cover.photo'])]
    #[TestWith(['scan'])]
    public function testAFieldIsFoundByItsPath(string $path): void
    {
        // WHEN
        $this->upload('content', $path);

        // THEN
        self::assertSame($path, $this->stored()->field->value);
    }

    #[TestWith(['title'])]
    #[TestWith(['cover'])]
    #[TestWith(['photo'])]
    #[TestWith(['pages.value'])]
    #[TestWith([''])]
    public function testAPathThatIsNoFileFieldIsRefused(string $path): void
    {
        try {
            // WHEN
            $this->upload('content', $path);
            self::fail('The path was accepted.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertEquals([new QueryFinding('field', 'query.no_file_field', \sprintf('The type "customer" has no file field "%s".', $path))], $refusal->findings);
        }
    }

    /** @param class-string<\Throwable> $refusal */
    #[TestWith(['01234567890', 'scan', FileTooLarge::class])]
    #[TestWith(['GIF89a', 'scan', FileNotAccepted::class])]
    #[TestWith(['content', 'pages', FileNotAccepted::class])]
    public function testAFileTheFieldDoesNotTakeLeavesNothing(string $content, string $path, string $refusal): void
    {
        try {
            // WHEN
            $this->upload($content, $path);
            self::fail('The file was accepted.');
        } catch (FileTooLarge|FileNotAccepted $exception) {
            // THEN
            self::assertInstanceOf($refusal, $exception);
            self::assertNull($this->files->find($this->type, new FileId(self::ID)));
            self::assertSame([], $this->storage->puts);
        }
    }

    public function testATypeThatIsNotThereIsRefused(): void
    {
        // THEN
        $this->expectException(TypeNotFound::class);

        // WHEN
        $this->upload('content', type: 'nothing');
    }

    public function testAFileForATypeThatWasClosedMeanwhileLeavesNothing(): void
    {
        // GIVEN
        $types = new InMemoryTypes();
        $types->save($this->type);
        $inspector = self::createStub(ContentInspector::class);
        $inspector->method('inspect')->willReturnCallback(function (LocalFile $file) use ($types): InspectedContent {
            $this->type->beginMigration(new MigrationId('0195c1a2-7b3e-7f10-9c44-000000000001'));
            $types->save($this->type);

            return new PathInspector()->inspect($file);
        });
        $this->uploadFile = new UploadFile(new GetType($types), new ImmediateTransaction(), $this->files, $this->storage, $inspector, new MockClock());

        try {
            // WHEN
            $this->upload('content');
            self::fail('It was taken.');
        } catch (TypeIsMigrating) {
            // THEN
            self::assertSame([], $this->storage->puts);
            self::assertNull($this->files->find($this->type, new FileId(self::ID)));
        }
    }

    private function upload(string $content, string $path = 'scan', string $type = 'customer'): bool
    {
        return ($this->uploadFile)(new TypeName($type), new FileId(self::ID), $path, new FileUpload(new FileName('a.txt'), new MediaType('text/plain'), new LocalFile($content)), new CallerIdentity('anna'));
    }

    private function stored(): StoredFile
    {
        return $this->files->find($this->type, new FileId(self::ID)) ?? self::fail('There is no such file.');
    }
}
