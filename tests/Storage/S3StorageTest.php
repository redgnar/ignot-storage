<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Application\Files\LocalFile;
use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;
use App\Infrastructure\Storage\FilesystemFactory;
use App\Infrastructure\Storage\FlysystemFileStorage;
use AsyncAws\S3\S3Client;
use League\Flysystem\FilesystemException;
use Symfony\Component\Process\Process;

final class S3StorageTest extends FileStorageTestCase
{
    private const string URL = 's3://app:app%%2Fsecret@%s?region=eu-central-1&endpoint=http://minio:9000';

    public function testAServerThatDoesNotAnswerIsNotWaitedForLong(): void
    {
        // GIVEN
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($silent);
        $url = \sprintf('s3://app:secret@storage-test?region=eu-central-1&endpoint=http://%s', stream_socket_get_name($silent, false));
        $failed = false;
        $began = microtime(true);

        // WHEN
        try {
            new FlysystemFileStorage(FilesystemFactory::create($url, 1))->read(new TypeName('customer'), new FileId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'));
        } catch (FilesystemException) {
            $failed = true;
        }

        // THEN
        self::assertTrue($failed);
        self::assertLessThan(3, microtime(true) - $began);
        fclose($silent);
    }

    public function testASlowUploadIsNotCutOff(): void
    {
        // GIVEN
        $server = new Process([\PHP_BINARY, __DIR__ . '/slow-server.php']);
        $server->start();
        $server->waitUntil(static fn(string $type, string $output): bool => str_contains($output, "\n"));
        $path = tempnam(sys_get_temp_dir(), 'file');
        self::assertIsString($path);
        // The last 4 MB wait in the buffers of the system, and nothing seems to move while they are read.
        file_put_contents($path, str_repeat('x', 8_000_000));
        $url = \sprintf('s3://app:secret@storage-test?region=eu-central-1&endpoint=http://%s', trim($server->getOutput()));
        $began = microtime(true);

        // WHEN
        new FlysystemFileStorage(FilesystemFactory::create($url, 4))->put(new TypeName('customer'), new FileId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), new LocalFile($path));

        // THEN
        self::assertGreaterThan(4, microtime(true) - $began);
        unlink($path);
        $server->stop();
    }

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
