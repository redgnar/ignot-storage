<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Filesystem;
use Symfony\Component\HttpClient\CurlHttpClient;

final class FilesystemFactory
{
    /** In seconds. */
    private const int LONGEST_TRANSFER = 3600;

    /** In bytes a second. */
    private const int SLOWEST_TRANSFER = 1000;

    /**
     * @param string $url file:///directory, or s3://key:secret@bucket?region=…&endpoint=…, where all but the bucket
     *                    can be left to the environment AWS clients read
     * @param int $seconds how long a transfer may stand still, while a worker waits for it
     */
    public static function create(#[\SensitiveParameter] string $url, int $seconds = 20): Filesystem
    {
        $parts = parse_url($url);
        $scheme = $parts['scheme'] ?? null;

        if ($scheme === 'file' && ($parts['path'] ?? '') !== '' && !isset($parts['host'])) {
            return new Filesystem(new WholeFilesAdapter($parts['path']));
        }

        if ($scheme !== 's3' || ($parts['host'] ?? '') === '') {
            throw new \InvalidArgumentException('FILE_STORAGE_URL is file:///directory or s3://key:secret@bucket?region=…&endpoint=….');
        }

        if (trim($parts['path'] ?? '', '/') !== '' || isset($parts['user']) !== isset($parts['pass'])) {
            throw new \InvalidArgumentException('FILE_STORAGE_URL of S3 names a whole bucket, and a key only together with its secret.');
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

        $http = new CurlHttpClient([
            // Counted from the last byte that came, it would also cut off a slow upload. So curl watches both directions.
            'timeout' => self::LONGEST_TRANSFER,
            'max_duration' => self::LONGEST_TRANSFER,
            'max_connect_duration' => $seconds,
            'extra' => ['curl' => [\CURLOPT_LOW_SPEED_LIMIT => self::SLOWEST_TRANSFER, \CURLOPT_LOW_SPEED_TIME => $seconds]],
        ]);
        $client = new S3Client($configuration, httpClient: $http);

        return new Filesystem(new AsyncAwsS3Adapter($client, $parts['host'], visibility: new OwnedByTheBucket()));
    }
}
