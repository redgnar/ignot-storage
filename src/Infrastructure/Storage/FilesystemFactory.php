<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

final class FilesystemFactory
{
    /**
     * @param string $url file:///directory, or s3://key:secret@bucket?region=…&endpoint=…, where all but the bucket
     *                    can be left to the environment AWS clients read
     */
    public static function create(#[\SensitiveParameter] string $url): Filesystem
    {
        $parts = parse_url($url);
        $scheme = $parts['scheme'] ?? null;

        if ($scheme === 'file' && ($parts['path'] ?? '') !== '' && !isset($parts['host'])) {
            return new Filesystem(new LocalFilesystemAdapter($parts['path']));
        }

        if ($scheme !== 's3' || ($parts['host'] ?? '') === '') {
            throw new \InvalidArgumentException('FILE_STORAGE_URL is file:///directory or s3://key:secret@bucket?region=…&endpoint=….');
        }

        parse_str($parts['query'] ?? '', $options);
        $configuration = [];

        foreach ($options as $name => $value) {
            if (!\in_array($name, ['region', 'endpoint'], true) || !\is_string($value)) {
                throw new \InvalidArgumentException('FILE_STORAGE_URL of S3 takes a region and an endpoint, and nothing else.');
            }

            $configuration[$name] = $value;
        }

        if (isset($configuration['endpoint'])) {
            // A server of one's own rarely has a host name for each bucket.
            $configuration['pathStyleEndpoint'] = 'true';
        }

        if (isset($parts['user'], $parts['pass'])) {
            $configuration['accessKeyId'] = rawurldecode($parts['user']);
            $configuration['accessKeySecret'] = rawurldecode($parts['pass']);
        }

        $client = new S3Client($configuration);

        return new Filesystem(new AsyncAwsS3Adapter($client, $parts['host'], visibility: new OwnedByTheBucket()));
    }
}
