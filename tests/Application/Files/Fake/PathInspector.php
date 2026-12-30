<?php

declare(strict_types=1);

namespace App\Tests\Application\Files\Fake;

use App\Application\Files\InspectedContent;
use App\Application\Files\LocalFile;
use App\Application\Files\Port\ContentInspector;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileSize;
use App\Domain\Types\Field\MediaType;

/** Takes the path for the content. */
final class PathInspector implements ContentInspector
{
    public function inspect(LocalFile $file): InspectedContent
    {
        return new InspectedContent(new FileSize(\strlen($file->path)), new FileHash(hash('sha256', $file->path)), new MediaType(str_starts_with($file->path, 'GIF89a') ? 'image/gif' : 'text/plain'));
    }
}
