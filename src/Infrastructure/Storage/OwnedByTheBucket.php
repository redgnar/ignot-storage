<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use League\Flysystem\AsyncAwsS3\VisibilityConverter;
use League\Flysystem\Visibility;

/** A bucket without access lists refuses every list but this one, also "private". */
final readonly class OwnedByTheBucket implements VisibilityConverter
{
    public function visibilityToAcl(string $visibility): string
    {
        return 'bucket-owner-full-control';
    }

    public function aclToVisibility(array $grants): string
    {
        return Visibility::PRIVATE;
    }

    public function defaultForDirectories(): string
    {
        return Visibility::PRIVATE;
    }
}
