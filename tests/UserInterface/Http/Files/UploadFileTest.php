<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Files;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

final class UploadFileTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private const string ADDRESS = '/files/contract/' . self::ID . '?field=scan';

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', <<<'JSON'
            {"name": "contract", "description": "A contract.", "fields": [
                {"name": "number", "kind": "integer", "classification": "public", "description": "A number."},
                {"name": "scan", "kind": "file", "media_types": ["text/plain", "application/pdf"], "max_size": 10, "classification": "public", "description": "A scan."}
            ]}
            JSON);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->sent);
        parent::tearDown();
    }

    public function testAFileIsStoredOnceHoweverOftenItIsSent(): void
    {
        // WHEN
        $first = $this->upload($this->file('content'), strtr(self::ADDRESS, [self::ID => strtoupper(self::ID)]));
        $second = $this->upload($this->file('content'));

        // THEN
        self::assertSame([201, '{"id":"' . self::ID . '"}'], [$first->getStatusCode(), $first->getContent()]);
        self::assertSame([204, ''], [$second->getStatusCode(), $second->getContent()]);
        self::assertStringEqualsFile('/tmp/files/contract/' . self::ID, 'content');
    }

    public function testAnotherFileUnderTheSameIdIsAConflict(): void
    {
        // GIVEN
        $this->upload($this->file('content'));

        // WHEN
        $response = $this->upload($this->file('other'));

        // THEN
        self::assertProblem(409, [], $response);
    }

    /** @param list<array<string, string>> $errors */
    #[DataProvider('refusals')]
    public function testAFileTheFieldDoesNotTakeIsRefused(string $content, string $mediaType, int $status, array $errors): void
    {
        // WHEN
        $response = $this->upload($this->file($content, $mediaType));

        // THEN
        self::assertProblem($status, $errors, $response);
    }

    /** @return iterable<string, array{string, string, int, list<array<string, string>>}> */
    public static function refusals(): iterable
    {
        yield 'too large' => ['01234567890', 'text/plain', 413, []];
        yield 'a media type that is not allowed' => ['a', 'text/csv', 422, [['part' => 'file', 'code' => 'file.media_type_not_allowed']]];
        yield 'not what it says' => ['GIF89a', 'application/pdf', 422, [['part' => 'file', 'code' => 'file.not_as_declared']]];
    }

    public function testEverythingWrongWithTheRequestIsRefusedAtOnce(): void
    {
        // WHEN
        $response = $this->upload(null, '/files/contract/1?field=scan', caller: null);

        // THEN
        self::assertProblem(400, [
            ['parameter' => 'id', 'code' => 'path.not_valid'],
            ['header' => 'Caller-Identity', 'code' => 'header.not_valid'],
            ['part' => 'file', 'code' => 'part.not_valid'],
        ], $response);
    }

    public function testANameThatCannotBeKeptIsRefused(): void
    {
        // WHEN
        $response = $this->upload($this->file('a', name: "a\n"));

        // THEN
        self::assertProblem(400, [['part' => 'file', 'code' => 'part.not_valid']], $response);
    }

    public function testSeveralFilesInOnePartAreRefused(): void
    {
        // WHEN
        $response = $this->upload([$this->file('a'), $this->file('b')]);

        // THEN
        self::assertProblem(400, [['part' => 'file', 'code' => 'part.not_valid']], $response);
    }

    public function testAnUploadThatWasNotReceivedIsAFailure(): void
    {
        // WHEN
        $response = $this->upload(new UploadedFile('', 'a.txt', 'text/plain', \UPLOAD_ERR_CANT_WRITE, true));

        // THEN
        self::assertSame(500, $response->getStatusCode());
    }

    /** @param list<array<string, string>> $errors */
    #[DataProvider('queries')]
    public function testTheFieldHasToBeOneForFiles(string $query, array $errors): void
    {
        // WHEN
        $response = $this->upload($this->file('a'), '/files/contract/' . self::ID . $query);

        // THEN
        self::assertProblem(400, $errors, $response);
    }

    /** @return iterable<string, array{string, list<array<string, string>>}> */
    public static function queries(): iterable
    {
        yield 'none' => ['', [['parameter' => 'field', 'code' => 'query.not_valid']]];
        yield 'one of another kind' => ['?field=number', [['parameter' => 'field', 'code' => 'query.no_file_field']]];
        yield 'one that is not there' => ['?field=photo', [['parameter' => 'field', 'code' => 'query.no_file_field']]];
        yield 'something else too' => ['?field=scan&name=a', [['parameter' => 'name', 'code' => 'query.unknown_parameter']]];
    }

    public function testATypeThatIsNotThereHasNoFiles(): void
    {
        self::assertProblem(404, [], $this->upload($this->file('a'), '/files/nothing/' . self::ID . '?field=scan'));
    }

    public function testBytesAloneAreRefused(): void
    {
        // WHEN
        $response = $this->send('PUT', self::ADDRESS, 'content', 'text/plain', 'anna');

        // THEN
        self::assertProblem(415, [], $response);
    }

    /** @param UploadedFile|list<UploadedFile>|null $file */
    private function upload(UploadedFile|array|null $file, string $uri = self::ADDRESS, ?string $caller = 'anna'): Response
    {
        return $this->send('PUT', $uri, type: 'multipart/form-data; boundary=x', caller: $caller, files: $file === null ? [] : ['file' => $file]);
    }

    private function file(string $content, string $mediaType = 'text/plain; charset=utf-8', string $name = 'a.txt'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'file');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->sent[] = $path;

        return new UploadedFile($path, $name, $mediaType, test: true);
    }
}
