<?php

declare(strict_types=1);

namespace App\Tests\Storage;

final class DirectoryStorageTest extends FileStorageTestCase
{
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
