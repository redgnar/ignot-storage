<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Storage;

use App\Application\Files\LocalFile;
use App\Infrastructure\Storage\FinfoContentInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FinfoContentInspectorTest extends TestCase
{
    #[DataProvider('contents')]
    public function testItTellsWhatAFileLooksLike(string $bytes, string $looksLike): void
    {
        // GIVEN
        $path = tempnam(sys_get_temp_dir(), 'file');
        self::assertIsString($path);

        try {
            file_put_contents($path, $bytes);

            // WHEN
            $content = new FinfoContentInspector()->inspect(new LocalFile($path));

            // THEN
            self::assertSame([\strlen($bytes), hash('sha256', $bytes), $looksLike], [$content->size->value, $content->hash->value, $content->looksLike->value]);
        } finally {
            unlink($path);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function contents(): iterable
    {
        yield 'a PNG' => [base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true), 'image/png'];
        yield 'an SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml'];
        yield 'HTML' => ['<!DOCTYPE html><html><body>a</body></html>', 'text/html'];
        yield 'a PDF' => ["%PDF-1.4\n%\u{e2}\n", 'application/pdf'];
        yield 'plain text' => ["a;b\n1;2\n", 'text/plain'];
        yield 'nothing' => ['', 'application/x-empty'];
    }
}
