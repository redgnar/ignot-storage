<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use AsyncAws\S3\S3Client;

final class S3StorageTest extends FileStorageTestCase
{
    private const string URL = 's3://app:app%%2Fsecret@%s?region=eu-central-1&endpoint=http://minio:9000';

    protected function url(): string
    {
        $client = new S3Client(['region' => 'eu-central-1', 'endpoint' => 'http://minio:9000', 'pathStyleEndpoint' => 'true', 'accessKeyId' => 'app', 'accessKeySecret' => 'app/secret']);

        if (!$client->bucketExists(['Bucket' => 'storage-test'])->isSuccess()) {
            $client->createBucket(['Bucket' => 'storage-test'])->resolve();
        }

        return \sprintf(self::URL, 'storage-test');
    }

    protected function brokenUrl(): string
    {
        return \sprintf(self::URL, 'no-such-bucket');
    }
}
