<?php

declare(strict_types=1);

namespace App\Tests\Domain\Files;

use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileTextsTest extends TestCase
{
    /** @param class-string<FieldPath|FileHash|FileId|FileName> $class */
    #[DataProvider('accepted')]
    public function testItKeepsAValidValue(string $class, string $value, ?string $kept = null): void
    {
        // WHEN
        $object = new $class($value);

        // THEN
        self::assertSame($kept ?? $value, $object->value);
    }

    /** @return iterable<string, array{0: class-string<FieldPath|FileHash|FileId|FileName>, 1: string, 2?: string}> */
    public static function accepted(): iterable
    {
        yield 'an id' => [FileId::class, '0195C1A2-7b3e-7f10-9c44-2a6d5e8f0b99', '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99'];
        yield 'the shortest name' => [FileName::class, '.'];
        yield 'the longest name' => [FileName::class, str_repeat('ż', 255)];
        yield 'a name with quotes and spaces' => [FileName::class, ' Umowa "nr 1".pdf'];
        yield 'a hash' => [FileHash::class, str_repeat('0123456789abcdef', 4)];
        yield 'the path of a field' => [FieldPath::class, 'a'];
        yield 'the longest path' => [FieldPath::class, str_repeat('a', 24) . '.' . str_repeat('b_1', 8)];
    }

    /** @param class-string<FieldPath|FileHash|FileId|FileName> $class */
    #[DataProvider('refused')]
    public function testItRefusesAValueThatIsNotOne(string $class, string $value, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        new $class($value);
    }

    /** @return iterable<string, array{class-string<FieldPath|FileHash|FileId|FileName>, string, string}> */
    public static function refused(): iterable
    {
        foreach (['', 'a/b', 'a\b', "a\n", "a\u{85}", "a\xFF", str_repeat('ż', 256)] as $name) {
            yield 'the name ' . json_encode($name, \JSON_INVALID_UTF8_SUBSTITUTE) => [FileName::class, $name, 'The name of a file has 1 to 255 characters, without slashes and control characters.'];
        }

        foreach (['', str_repeat('a', 63), str_repeat('a', 65), str_repeat('A', 64), str_repeat('a', 64) . "\n"] as $hash) {
            yield 'the hash ' . json_encode($hash) => [FileHash::class, $hash, 'A SHA-256 is written with 64 hexadecimal digits in lowercase.'];
        }

        foreach (['', '.a', 'a.', 'a.b.c', 'A', '1a', "a\n", 'a-b', str_repeat('a', 25) . '.' . str_repeat('b', 24)] as $path) {
            yield 'the path ' . json_encode($path) => [FieldPath::class, $path, 'The path of a field is its name, after the name of the structure or the list it is in.'];
        }

        foreach (['a0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99', "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99\n", '0195c1a2-7b3e-4f10-9c44-2a6d5e8f0b99'] as $id) {
            yield 'the id ' . json_encode($id) => [FileId::class, $id, 'The id of a file is a UUID of version 7.'];
        }
    }
}
