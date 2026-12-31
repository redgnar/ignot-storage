<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Files;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class SelectFactsTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b1';

    protected function setUp(): void
    {
        parent::setUp();
        $field = '"classification": "public", "description": "A field."';
        $this->send('POST', '/types', \sprintf('{"name": "contract", "description": "A contract.", "versioned": true, "fields": [{"name": "scan", "kind": "file", %1$s}, {"name": "cover", "kind": "file", %1$s}, {"name": "pages", "kind": "list", "of": {"kind": "file"}, %1$s}, {"name": "parts", "kind": "list", "of": {"kind": "structure", "fields": [{"name": "photo", "kind": "file", %1$s}]}, %1$s}]}', $field));

        foreach (['1' => 'scan', '2' => 'pages', '3' => 'parts.photo'] as $number => $name) {
            file_put_contents('/tmp/sent.txt', 'content');
            $sent = new UploadedFile('/tmp/sent.txt', 'żółw.txt', 'text/plain', test: true);
            self::assertSame(201, $this->send('PUT', '/files/contract/' . self::ID . $number . '?field=' . $name, type: 'multipart/form-data; boundary=x', caller: 'anna', files: ['file' => $sent])->getStatusCode());
        }

        $content = \sprintf('{"scan": "%1$s1", "pages": ["%1$s2"], "parts": [{"photo": "%1$s3"}]}', self::ID);
        self::assertSame(201, $this->send('PUT', '/objects/contract/' . self::ID . '9', $content, caller: 'anna')->getStatusCode());
    }

    protected function tearDown(): void
    {
        foreach ([1, 2, 3] as $number) {
            if (is_file('/tmp/files/contract/' . self::ID . $number)) {
                unlink('/tmp/files/contract/' . self::ID . $number);
            }
        }

        parent::tearDown();
    }

    /** @param array<string, mixed> $content */
    #[DataProvider('selections')]
    public function testItIsShownBesideTheId(string $select, array $content): void
    {
        // WHEN
        $one = self::json($this->send('GET', '/objects/contract/' . self::ID . '9?select=' . $select));
        $page = self::json($this->send('GET', '/objects/contract?select=' . $select));

        // THEN
        self::assertSame($content, $one['content']);
        self::assertSame([$content], array_column((array) $page['objects'], 'content'));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function selections(): iterable
    {
        yield 'some of it' => ['scan{size,name}', ['scan' => ['id' => self::ID . '1', 'size' => 7, 'name' => 'żółw.txt']]];
        yield 'all of it' => ['scan{*}', ['scan' => ['id' => self::ID . '1', 'name' => 'żółw.txt', 'media_type' => 'text/plain', 'size' => 7, 'sha256' => hash('sha256', 'content')]]];
        yield 'in lists' => ['pages{size},parts{photo{media_type}}', ['pages' => [['id' => self::ID . '2', 'size' => 7]], 'parts' => [['photo' => ['id' => self::ID . '3', 'media_type' => 'text/plain']]]]];
        yield 'beside one that stays an id' => ['pages,scan{size}', ['pages' => [self::ID . '2'], 'scan' => ['id' => self::ID . '1', 'size' => 7]]];
        yield 'no file' => ['cover{name}', ['cover' => null]];
    }

    public function testARevisionShowsAFileAsItsId(): void
    {
        // GIVEN
        $revision = '/objects/contract/' . self::ID . '9/revisions/1?select=scan';

        // THEN
        self::assertSame(['scan' => self::ID . '1'], self::json($this->send('GET', $revision))['content']);
        self::assertProblem(400, [['parameter' => 'select', 'code' => 'query.not_valid']], $this->send('GET', $revision . '{name}'));
    }
}
