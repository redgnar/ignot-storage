<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Files;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

final class DownloadFileTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private const string OTHER = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12';

    private const string ADDRESS = '/files/contract/' . self::ID;

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', <<<'JSON'
            {"name": "contract", "description": "A contract.", "versioned": true, "fields": [
                {"name": "scan", "kind": "file", "classification": "public", "description": "A scan."}
            ]}
            JSON);
        $this->send('POST', '/types', '{"name": "note", "description": "A note.", "fields": [{"name": "text", "kind": "text", "classification": "public", "description": "A text."}]}');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->sent);
        parent::tearDown();
    }

    public function testAFileComesBackAsItWasSentAndIsNeverShownByABrowser(): void
    {
        // GIVEN
        $this->upload('<html>content', 'text/html', 'a "żółć" 100%.html');
        $this->haveFile(self::ID);

        // WHEN
        $response = $this->send('GET', self::ADDRESS);

        // THEN
        self::assertSame([200, '<html>content'], [$response->getStatusCode(), $this->bytes()]);
        self::assertSame([
            'text/html',
            '13',
            'attachment; filename="a \"____\" 100_.html"; filename*=utf-8\'\'a%20%22%C5%BC%C3%B3%C5%82%C4%87%22%20100%25.html',
            '"' . hash('sha256', '<html>content') . '"',
            "default-src 'none'; sandbox",
            'nosniff',
            'no-cache, private',
        ], array_map(static fn(string $name): ?string => $response->headers->get($name), ['Content-Type', 'Content-Length', 'Content-Disposition', 'ETag', 'Content-Security-Policy', 'X-Content-Type-Options', 'Cache-Control']));
    }

    public function testWhoHasTheBytesDoesNotGetThemAgain(): void
    {
        // GIVEN
        $this->upload('content');
        $this->haveFile(self::ID);
        $etag = (string) $this->send('GET', self::ADDRESS)->headers->get('ETag');
        unlink('/tmp/files/contract/' . self::ID);

        // WHEN
        $response = $this->send('GET', self::ADDRESS, headers: ['If-None-Match' => $etag]);

        // THEN
        self::assertSame([304, ''], [$response->getStatusCode(), $this->bytes()]);
        self::assertNull($response->headers->get('Content-Type'));
    }

    public function testAFileOfAnEarlierRevisionIsStillThere(): void
    {
        // GIVEN
        $this->upload('first');
        $this->upload('second', id: self::OTHER);
        $this->haveFile(self::ID);
        $this->haveFile(self::OTHER);
        $this->send('DELETE', '/objects/contract/' . self::ID, caller: 'anna');

        // THEN
        foreach ([self::ID => 'first', self::OTHER => 'second'] as $id => $bytes) {
            self::assertSame(200, $this->send('GET', '/files/contract/' . $id)->getStatusCode());
            self::assertSame($bytes, $this->bytes());
        }
    }

    #[TestWith(['/files/contract/' . self::ID])]
    #[TestWith(['/files/contract/' . self::OTHER])]
    #[TestWith(['/files/note/' . self::ID])]
    #[TestWith(['/files/nothing/' . self::ID])]
    public function testAFileNoObjectHasIsNotFound(string $address): void
    {
        // GIVEN
        $this->upload('content');

        // THEN
        self::assertProblem(404, [], $this->send('GET', $address));
    }

    public function testAnIdThatIsNoneIsRefused(): void
    {
        self::assertProblem(400, [['parameter' => 'id', 'code' => 'path.not_valid']], $this->send('GET', '/files/contract/1'));
    }

    public function testBytesTheStorageLostAreAFailure(): void
    {
        // GIVEN
        $this->upload('content');
        $this->haveFile(self::ID);
        unlink('/tmp/files/contract/' . self::ID);

        // THEN
        self::assertProblem(500, [], $this->send('GET', self::ADDRESS));
    }

    public function testAWriteIsToldWhichFileItCannotHave(): void
    {
        self::assertProblem(422, [['pointer' => '/scan', 'code' => 'object.no_such_file']], $this->write(self::ID));
    }

    private function haveFile(string $file): void
    {
        self::assertContains($this->write($file)->getStatusCode(), [201, 204]);
    }

    private function write(string $file): Response
    {
        return $this->send('PUT', '/objects/contract/' . self::ID, \sprintf('{"scan": "%s"}', $file), caller: 'anna');
    }

    private function upload(string $content, string $mediaType = 'text/plain', string $name = 'a.txt', string $id = self::ID): void
    {
        $path = tempnam(sys_get_temp_dir(), 'file');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->sent[] = $path;
        $response = $this->send('PUT', '/files/contract/' . $id . '?field=scan', type: 'multipart/form-data; boundary=x', caller: 'anna', files: ['file' => new UploadedFile($path, $name, $mediaType, test: true)]);
        self::assertSame(201, $response->getStatusCode());
    }
}
