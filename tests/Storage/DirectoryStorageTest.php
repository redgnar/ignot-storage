<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;
use App\Infrastructure\Storage\FilesystemFactory;
use App\Infrastructure\Storage\FlysystemFileStorage;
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
