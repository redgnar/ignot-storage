<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Application\Files\LocalFile;
use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;
use App\Infrastructure\Storage\FilesystemFactory;
use App\Infrastructure\Storage\FlysystemFileStorage;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use PHPUnit\Framework\TestCase;

/** What every storage has to do in the same way. */
abstract class FileStorageTestCase extends TestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private const string PLACE = 'customer/' . self::ID;

    private Filesystem $files;

    /** @var list<string> */
    private array $sent = [];

    /** The address of an empty storage. */
    abstract protected function url(): string;

    /** The address of one nothing can be written to. */
    abstract protected function brokenUrl(): string;

    public static function setUpBeforeClass(): void
    {
        stream_wrapper_register('broken', BrokenStream::class);
    }

    public static function tearDownAfterClass(): void
    {
        stream_wrapper_unregister('broken');
    }

    protected function setUp(): void
    {
        $this->files = FilesystemFactory::create($this->url());
    }

    protected function tearDown(): void
    {
        $this->files->deleteDirectory('customer');
        array_map(unlink(...), $this->sent);
    }

    public function testItKeepsEveryByte(): void
    {
        // GIVEN
        $bytes = implode('', array_map(chr(...), range(0, 255)));

        // WHEN
        $this->put($bytes);

        // THEN
        self::assertSame($bytes, stream_get_contents($this->read(self::ID)));
    }

    public function testWhatIsThereIsReplaced(): void
    {
        // GIVEN
        $this->put('something longer');

        // WHEN
        $this->put('short');

        // THEN
        self::assertSame('short', $this->files->read(self::PLACE));
    }

    public function testAnEmptyFileIsAFile(): void
    {
        // WHEN
        $this->put('');

        // THEN
        self::assertSame(0, $this->files->fileSize(self::PLACE));
    }

    public function testALargeFileDoesNotPassThroughTheMemory(): void
    {
        // GIVEN
        $large = $this->file('');
        $handle = fopen($large->path, 'w');
        self::assertIsResource($handle);

        for ($megabyte = 0; $megabyte < 64; ++$megabyte) {
            fwrite($handle, random_bytes(1024 * 1024));
        }

        fclose($handle);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        // WHEN
        new FlysystemFileStorage($this->files)->put(new TypeName('customer'), new FileId(self::ID), $large);

        // THEN
        $stored = $this->read(self::ID);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stored);
        self::assertSame(hash_file('sha256', $large->path), hash_final($hash));
        self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testBytesThatAreNotThereAreAFailure(): void
    {
        // THEN
        $this->expectException(FilesystemException::class);

        // WHEN
        $this->read(self::ID);
    }

    public function testAnUploadThatBreaksOffLeavesWhatWasThere(): void
    {
        // GIVEN
        $this->put('content');
        $broken = fopen('broken://file', 'r');
        self::assertIsResource($broken);

        $brokenOff = false;

        // WHEN
        try {
            $this->files->writeStream(self::PLACE, $broken);
        } catch (\RuntimeException) {
            $brokenOff = true;
        }

        // THEN
        self::assertTrue($brokenOff);
        self::assertSame('content', $this->files->read(self::PLACE));
        self::assertCount(1, $this->files->listContents('customer')->toArray());
    }

    public function testAFailureIsNotSilent(): void
    {
        // THEN
        $this->expectException(FilesystemException::class);

        // WHEN
        new FlysystemFileStorage(FilesystemFactory::create($this->brokenUrl()))->put(new TypeName('customer'), new FileId(self::ID), $this->file('a'));
    }

    /** @return resource */
    private function read(string $id): mixed
    {
        return new FlysystemFileStorage($this->files)->read(new TypeName('customer'), new FileId($id))->stream;
    }

    private function put(string $bytes): void
    {
        new FlysystemFileStorage($this->files)->put(new TypeName('customer'), new FileId(self::ID), $this->file($bytes));
    }

    private function file(string $bytes): LocalFile
    {
        $path = tempnam(sys_get_temp_dir(), 'file');
        self::assertIsString($path);
        file_put_contents($path, $bytes);
        $this->sent[] = $path;

        return new LocalFile($path);
    }
}
