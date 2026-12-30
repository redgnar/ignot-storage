<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Application\Files\InspectedContent;
use App\Application\Files\LocalFile;
use App\Application\Files\Port\ContentInspector;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileSize;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\MediaType;

final readonly class FinfoContentInspector implements ContentInspector
{
    public function inspect(LocalFile $file): InspectedContent
    {
        clearstatcache(true, $file->path);
        $size = filesize($file->path);
        $hash = hash_file('sha256', $file->path);
        $type = new \finfo(\FILEINFO_MIME_TYPE)->file($file->path);

        if ($size === false || $hash === false || $type === false) {
            throw new \RuntimeException('The uploaded file cannot be read.');
        }

        return new InspectedContent(new FileSize($size), new FileHash($hash), self::mediaType($type));
    }

    /** For some documents finfo says two media types without anything between them. */
    private static function mediaType(string $guess): MediaType
    {
        try {
            return new MediaType(strtolower($guess));
        } catch (ValueNotValid) {
            return new MediaType('application/octet-stream');
        }
    }
}
