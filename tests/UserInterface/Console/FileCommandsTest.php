<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Tests\UserInterface\Http\ApiTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class FileCommandsTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private const string OTHER = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12';

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', '{"name": "contract", "description": "A contract.", "erasable": true, "versioned": true, "fields": [{"name": "scan", "kind": "file", "classification": "public", "description": "A scan."}]}');
        $this->upload(self::ID);
    }

    protected function tearDown(): void
    {
        foreach ([self::ID, self::OTHER] as $id) {
            if (is_file('/tmp/files/contract/' . $id)) {
                unlink('/tmp/files/contract/' . $id);
            }
        }

        parent::tearDown();
    }

    public function testAnErasedFileIsGoneAtOnceAndItsBytesWithThePurge(): void
    {
        // GIVEN
        $this->send('PUT', '/objects/contract/' . self::ID, \sprintf('{"scan": "%s"}', self::ID), caller: 'anna');
        $this->send('DELETE', '/objects/contract/' . self::ID . '?erase=true', caller: 'anna');

        // THEN
        self::assertProblem(410, [], $this->send('GET', '/files/contract/' . self::ID));
        self::assertProblem(410, [], $this->send('PUT', '/files/contract/' . self::ID . '?field=scan', type: 'multipart/form-data; boundary=x', caller: 'anna', files: ['file' => self::file()]));
        self::assertSame([0, ''], $this->execute('app:files:purge'));
        self::assertFileExists('/tmp/files/contract/' . self::ID);
        $this->age(self::ID);
        self::assertSame([0, "Files removed: 1\n"], $this->execute('app:files:purge'));
        self::assertFileDoesNotExist('/tmp/files/contract/' . self::ID);
        self::assertProblem(404, [], $this->send('GET', '/files/contract/' . self::ID));
        self::assertSame([0, ''], $this->execute('app:files:purge'));
    }

    public function testAFileNobodyNamedIsReportedAndRemovedWithoutItsName(): void
    {
        // GIVEN
        $line = 'contract/' . self::ID . ': field scan, 7 bytes, uploaded by <info>anna</info> at 2026-01-01T00:00:00+00:00';
        $before = $this->execute('app:files:check');
        $this->age(self::ID);

        // THEN
        self::assertSame(0, $before[0]);
        self::assertStringEndsWith("Not named by an object: 1\n", $before[1]);
        self::assertSame([1, "Not removed in time: {$line}\nNot removed in time: 1\n"], $this->execute('app:files:check'));
        self::assertSame([0, "No object has named {$line}\nFiles removed: 1\n"], $this->execute('app:files:purge'));
        self::assertSame([0, "Nothing found.\n"], $this->execute('app:files:check'));
    }

    public function testBytesThatCannotBeRemovedAreAFailure(): void
    {
        // GIVEN
        $this->upload(self::OTHER);
        $this->age(self::ID);
        $this->age(self::OTHER);
        unlink('/tmp/files/contract/' . self::ID);
        mkdir('/tmp/files/contract/' . self::ID . '/x', recursive: true);

        // WHEN
        [$status, $output] = $this->execute('app:files:purge');
        rmdir('/tmp/files/contract/' . self::ID . '/x');
        rmdir('/tmp/files/contract/' . self::ID);

        // THEN
        self::assertSame(1, $status);
        self::assertStringContainsString('Not removed: contract/' . self::ID . ': ', $output);
        self::assertStringEndsWith("Files removed: 1\n", $output);
        self::assertStringNotContainsString('No object has named contract/' . self::ID, $output);
        [$status, $output] = $this->execute('app:files:purge');
        self::assertSame(0, $status);
        self::assertStringStartsWith('No object has named contract/' . self::ID, $output);
    }

    public function testMissingBytesAreAFailureWhateverIsFoundAfterThem(): void
    {
        // GIVEN
        $this->send('PUT', '/objects/contract/' . self::ID, \sprintf('{"scan": "%s"}', self::ID), caller: 'anna');
        $this->upload(self::OTHER);
        unlink('/tmp/files/contract/' . self::ID);

        // WHEN
        [$status, $output] = $this->execute('app:files:check');

        // THEN
        self::assertSame(1, $status);
        self::assertStringEndsWith("Bytes missing in the storage: 1\nNot named by an object: 1\n", $output);
    }

    private function age(string $id): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $connection->update('data_contract_files', ['created_at' => '2026-01-01 00:00:00'], ['id' => $id]);
    }

    /** @return array{int, string} the status and what it wrote */
    private function execute(string $command): array
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::fail('There is no kernel.'))->find($command));

        return [$tester->execute([]), $tester->getDisplay()];
    }

    private function upload(string $id): void
    {
        self::assertSame(201, $this->send('PUT', '/files/contract/' . $id . '?field=scan', type: 'multipart/form-data; boundary=x', caller: '<info>anna</info>', files: ['file' => self::file()])->getStatusCode());
    }

    private static function file(): UploadedFile
    {
        $path = '/tmp/sent.txt';
        file_put_contents($path, 'content');

        return new UploadedFile($path, 'private name.txt', 'text/plain', test: true);
    }
}
