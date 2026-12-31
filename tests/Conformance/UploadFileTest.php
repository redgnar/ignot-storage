<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Files\FileUpload;
use App\Application\Files\LocalFile;
use App\Application\Files\UploadFile;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Types\GetType;
use App\Domain\Files\Exception\FileIdTaken;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\StoredFile;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use App\Infrastructure\Storage\FinfoContentInspector;
use App\Tests\Application\Files\Fake\InMemoryStorage;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class UploadFileTest extends ObjectsConformanceTestCase
{
    private Type $type;

    private InMemoryStorage $storage;

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->type = $this->define('contract', [['name' => 'scan', 'kind' => 'file']]);
        $this->storage = new InMemoryStorage();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->sent);
        parent::tearDown();
    }

    public function testWhatIsKnownAboutAFileIsKept(): void
    {
        // GIVEN
        $name = str_repeat('😀', 254) . ' ';
        $mediaType = 'a/' . str_repeat('b', 125);
        $caller = str_repeat('c', 200);

        // WHEN
        $new = $this->upload($this->connection, 1, 'content', $name, $mediaType, $caller);

        // THEN
        self::assertTrue($new);
        $file = $this->stored(1);
        self::assertTrue($file->isStored());
        self::assertSame(['scan', $name, $mediaType, 7, hash('sha256', 'content')], [$file->field->value, $file->facts->name->value, $file->facts->mediaType->value, $file->facts->size->value, $file->facts->hash->value]);
        self::assertSame([$caller, '2026-12-29T11:00:00+00:00'], [$file->uploaded->by->value, $file->uploaded->at->format(\DATE_ATOM)]);
        self::assertNull($this->connection->fetchOne('SELECT object_id FROM data_contract_files'));
    }

    public function testAFileIsKnownBeforeItsBytesAreStored(): void
    {
        // GIVEN
        $this->storage->failure = new \RuntimeException('The storage is away.');

        try {
            // WHEN
            $this->upload($this->connection, 1, 'content');
            self::fail('The file was stored.');
        } catch (\RuntimeException) {
            // THEN
            self::assertSame('uploading', $this->otherConnection()->fetchOne('SELECT state FROM data_contract_files'));
        }
    }

    public function testOfTwoFilesSentAtOnceUnderOneIdOneIsRefused(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $attempts = 0;
        $refused = false;

        // WHEN
        try {
            $this->upload($this->connection, 1, 'content', meanwhile: function () use ($other, &$attempts): void {
                try {
                    ++$attempts === 1 && $this->upload($other, 1, 'something else');
                } catch (WriteInterrupted) {
                }
            });
        } catch (FileIdTaken) {
            $refused = true;
        }

        // THEN
        $first = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        self::assertSame(!$first, $refused);
        self::assertSame($first ? 7 : 14, $this->stored(1)->facts->size->value);
        self::assertCount(1, $this->storage->puts);
    }

    public function testTheSameFileSentTwiceAtOnceIsOneFile(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $attempts = 0;

        // WHEN
        $this->upload($this->connection, 1, 'content', meanwhile: function () use ($other, &$attempts): void {
            try {
                ++$attempts === 1 && $this->upload($other, 1, 'content');
            } catch (WriteInterrupted) {
            }
        });

        // THEN
        self::assertTrue($this->stored(1)->isStored());
        self::assertSame(1, (int) self::text($this->connection->fetchOne('SELECT COUNT(*) FROM data_contract_files')));
    }

    public function testAnUploadThatIsBehindDoesNotTakeAFileFromItsObject(): void
    {
        // GIVEN
        $this->storage->meanwhile = function (): void {
            $this->storage->meanwhile = null;
            $this->upload($this->connection, 1, 'content');
            $this->write($this->connection, 'contract', 7, \sprintf('{"scan": "%s"}', self::id(1)));
        };

        // WHEN
        $this->upload($this->connection, 1, 'content');

        // THEN
        self::assertSame(self::id(7), $this->stored(1)->object?->value);
        self::assertTrue($this->stored(1)->isStored());
    }

    public function testWhatIsSavedKeepsItsObject(): void
    {
        // GIVEN
        $this->upload($this->connection, 1, 'content');
        $this->write($this->connection, 'contract', 7, '{}');
        $file = $this->stored(1);
        $file->giveTo(new ObjectId(self::id(7)), new FieldPath('scan'));

        // WHEN
        new DbalFileRepository($this->connection)->save($this->type, $file);

        // THEN
        self::assertSame(self::id(7), $this->stored(1)->object?->value);
    }

    public function testAFileCanBelongOnlyToAnObjectThatIsThere(): void
    {
        // GIVEN
        $this->upload($this->connection, 1, 'content');

        // THEN
        $this->expectException(ForeignKeyConstraintViolationException::class);

        // WHEN
        $this->connection->update('data_contract_files', ['object_id' => self::id(9)], ['id' => self::id(1)]);
    }

    /** @param (callable(): void)|null $meanwhile what happens after no such file was found */
    private function upload(Connection $connection, int $number, string $content, string $name = 'a.txt', string $mediaType = 'text/plain', string $caller = 'somebody', ?callable $meanwhile = null): bool
    {
        $path = tempnam(sys_get_temp_dir(), 'file');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->sent[] = $path;

        return new UploadFile(
            new GetType(new DbalTypeRepository($connection, new TypeDefinitionParser())),
            new DbalWriteTransaction($connection, 1),
            new DbalFileRepository($connection),
            $this->storage,
            new FinfoContentInspector(),
            self::clock('12:00:00', $meanwhile),
        )(new TypeName('contract'), new FileId(self::id($number)), 'scan', new FileUpload(new FileName($name), new MediaType($mediaType), new LocalFile($path)), new CallerIdentity($caller));
    }

    private function stored(int $number): StoredFile
    {
        return new DbalFileRepository($this->connection)->find($this->type, new FileId(self::id($number))) ?? self::fail('There is no such file.');
    }

    private static function text(mixed $value): string
    {
        self::assertIsScalar($value);

        return (string) $value;
    }
}
