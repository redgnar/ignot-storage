<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Storage;

use App\Infrastructure\Storage\FilesystemFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FilesystemFactoryTest extends TestCase
{
    #[TestWith([''])]
    #[TestWith(['/var/files'])]
    #[TestWith(['file://var/files'])]
    #[TestWith(['ftp://host/files'])]
    #[TestWith(['s3://'])]
    #[TestWith(['s3://bucket?regoin=eu-central-1'])]
    #[TestWith(['s3://bucket/production?region=eu-central-1'])]
    #[TestWith(['s3://key@bucket?region=eu-central-1'])]
    #[TestWith(['s3://bucket?region[]=eu-central-1'])]
    public function testAnAddressItDoesNotUnderstandIsRefused(string $url): void
    {
        // THEN
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('FILE_STORAGE_URL');

        // WHEN
        FilesystemFactory::create($url);
    }
}
