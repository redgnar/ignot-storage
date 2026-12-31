<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;
use App\Infrastructure\Storage\FilesystemFactory;
use App\Infrastructure\Storage\FlysystemFileStorage;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToDeleteFile;
use PHPUnit\Framework\Attributes\TestWith;

final class DirectoryStorageTest extends FileStorageTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testWhereNothingWasEverWrittenNothingIsGone(bool $mounted): void
    {
        // GIVEN
        $directory = sys_get_temp_dir() . '/not-the-storage';

        if ($mounted) {
            mkdir($directory);
        }

        try {
            // WHEN
            new FlysystemFileStorage(FilesystemFactory::create('file://' . $directory))->remove(new TypeName('customer'), new FileId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'));
            self::fail('The file seemed to be removed.');
        } catch (UnableToDeleteFile $refusal) {
            // THEN
            self::assertStringContainsString('This is not the directory the files are written to', $refusal->getMessage());
        } finally {
            rmdir($directory);
        }
    }

    public function testAnErasureTakesWhatAKilledUploadLeftAndNothingOfOthers(): void
    {
        // GIVEN
        [$type, $id, $other] = [new TypeName('customer'), '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12'];
        $files = FilesystemFactory::create($this->url());
        $files->write("customer/$id", 'content');
        $files->write(".unfinished/customer.$id.0a1b", 'con');
        $files->write(".unfinished/customer.$other.0a1b", 'con');

        // WHEN
        new FlysystemFileStorage($files)->remove($type, new FileId($id));

        // THEN
        $left = array_map(static fn(StorageAttributes $file): string => $file->path(), $files->listContents('.unfinished')->toArray());
        $files->delete(".unfinished/customer.$other.0a1b");
        self::assertSame([".unfinished/customer.$other.0a1b"], $left);
    }

    protected function url(): string
    {
        return 'file:///tmp/storage-test';
    }

    protected function brokenUrl(): string
    {
        // Nobody can create a directory there, whoever they are.
        return 'file:///proc/storage-test';
    }
}
