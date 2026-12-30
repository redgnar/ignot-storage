<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Files\Exception\FileNotAccepted;
use App\Domain\Files\Exception\FileTooLarge;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Field\MediaTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class FileFieldTest extends FieldTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    protected static function kind(): string
    {
        return 'file';
    }

    public static function options(): iterable
    {
        yield 'nothing' => [[]];
        yield 'a value in every object' => [['required' => true]];
        yield 'its limits' => [['media_types' => ['application/pdf', 'image/png'], 'max_size' => 1]];
        yield 'the size it has anyway' => [['max_size' => 67_108_864], []];
        yield 'the most media types' => [['media_types' => self::mediaTypes(20)]];
        yield 'the longest media type' => [['media_types' => ['a/' . str_repeat('b', 125)]]];
    }

    public static function refusedOptions(): iterable
    {
        yield 'an index' => [['filterable' => true], ['filterable definition.not_filterable']];
        yield 'no media type' => [['media_types' => []], ['media_types schema.minItems']];
        yield 'too many media types' => [['media_types' => self::mediaTypes(21)], ['media_types schema.maxItems']];
        yield 'a group of media types' => [['media_types' => ['image/*']], ['media_types/0 schema.pattern']];
        yield 'a media type in capitals' => [['media_types' => ['image/PNG']], ['media_types/0 schema.pattern']];
        yield 'a media type too long' => [['media_types' => ['a/' . str_repeat('b', 126)]], ['media_types/0 schema.maxLength']];
        yield 'a media type twice' => [
            ['media_types' => ['image/png', 'image/gif', 'image/png', 'image/png']],
            ['media_types/2 definition.duplicate_media_type', 'media_types/3 definition.duplicate_media_type'],
        ];
        yield 'no size' => [['max_size' => 0], ['max_size schema.minimum']];
        yield 'a size over the highest' => [['max_size' => 67_108_865], ['max_size schema.maximum']];
    }

    public static function values(): iterable
    {
        yield 'an id' => [[], '"' . self::ID . '"', self::ID];
        yield 'an id in capitals' => [[], '"' . strtoupper(self::ID) . '"', self::ID];
    }

    public static function refusedValues(): iterable
    {
        foreach (['', 'scan.pdf', '2a6d5e8f-0b11-4f10-9c44-0195c1a27b3e', 'x' . self::ID, self::ID . '\n'] as $value) {
            yield '"' . $value . '"' => [[], '"' . $value . '"', 'The id of a file is a UUID of version 7.'];
        }
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'a number' => ['1'];
        yield 'an object' => ['{"id": "' . self::ID . '"}'];
    }

    public function testTheRepeatedMediaTypeNamesTheFirst(): void
    {
        // WHEN
        $refusal = self::assertRefused(
            ['/fields/0/media_types/2 definition.duplicate_media_type', '/fields/0/media_types/3 definition.duplicate_media_type'],
            self::document(['fields' => [self::field(['kind' => 'file', 'media_types' => ['image/png', 'image/gif', 'image/gif', 'image/gif']])]]),
        );

        // THEN
        foreach ($refusal->findings as $finding) {
            self::assertSame(['It is the same as media type 1.', 'image/gif'], [$finding->message, $finding->input]);
        }
    }

    public function testNobodyCanFilterByIt(): void
    {
        // WHEN
        $field = self::firstOf(self::parse([self::field(['kind' => 'file'])])->fields);

        // THEN
        self::assertInstanceOf(FileField::class, $field);
        self::assertFalse($field->filterable);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('acceptedFiles')]
    public function testItAcceptsAFile(array $options, int $size, string $declared, string $found): void
    {
        // WHEN
        $refusal = null;

        try {
            self::check($options, $size, $declared, $found);
        } catch (FileTooLarge|FileNotAccepted $refusal) {
        }

        // THEN
        self::assertNull($refusal);
    }

    /** @return iterable<string, array{array<string, mixed>, int, string, string}> */
    public static function acceptedFiles(): iterable
    {
        yield 'of any type' => [[], 67_108_864, 'application/x-anything', 'application/octet-stream'];
        yield 'of the highest size' => [['max_size' => 3], 3, 'text/plain', 'text/plain'];
        yield 'of an allowed type' => [['media_types' => ['image/gif', 'image/png']], 1, 'image/png', 'image/png'];
        yield 'of a type its content does not tell' => [['media_types' => ['text/csv']], 1, 'text/csv', 'text/plain'];
        yield 'of a text with a tag in it' => [[], 1, 'text/csv', 'text/html'];
        yield 'of a script with a tag in it' => [[], 1, 'application/javascript', 'text/html'];
        yield 'of an SVG called XML' => [[], 1, 'application/xml', 'image/svg+xml'];
        yield 'of an SVG that looks like HTML' => [[], 1, 'image/svg+xml', 'text/html'];
        yield 'of an animated PNG' => [[], 1, 'image/apng', 'image/png'];
        yield 'of a type whose name only begins like one' => [[], 1, 'application/pdf-notes', 'text/html'];
        yield 'of a format that has several names' => [[], 1, 'image/x-adobe-dng', 'image/tiff'];
    }

    /**
     * @param array<string, mixed> $options
     * @param class-string<\DomainException> $refusal
     */
    #[DataProvider('refusedFiles')]
    public function testItDoesNotAcceptAFile(array $options, int $size, string $declared, string $found, string $refusal, ?string $finding, string $message): void
    {
        try {
            // WHEN
            self::check($options, $size, $declared, $found);
            self::fail('The file was accepted.');
        } catch (FileTooLarge|FileNotAccepted $exception) {
            // THEN
            self::assertSame([$refusal, $message], [$exception::class, $exception->getMessage()]);
            self::assertSame($finding, $exception instanceof FileNotAccepted ? $exception->finding : null);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, int, string, string, class-string<\DomainException>, string|null, string}> */
    public static function refusedFiles(): iterable
    {
        yield 'too large' => [['max_size' => 3], 4, 'text/plain', 'text/plain', FileTooLarge::class, null, 'A file of this field has at most 3 bytes.'];
        yield 'of another type' => [
            ['media_types' => ['image/gif', 'image/png']], 1, 'text/plain', 'text/plain',
            FileNotAccepted::class, 'file.media_type_not_allowed', 'The field takes no "text/plain", only: image/gif, image/png.',
        ];

        foreach (['text/html', 'image/svg+xml', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'] as $found) {
            yield 'that looks like ' . $found => [
                [], 1, 'application/pdf', $found,
                FileNotAccepted::class, 'file.not_as_declared', \sprintf('The file was sent as "application/pdf", and looks like "%s".', $found),
            ];
        }
    }

    #[TestWith(['image/png'])]
    #[TestWith(['audio/mpeg'])]
    #[TestWith(['font/woff'])]
    #[TestWith(['video/mp4'])]
    #[TestWith(['application/pdf'])]
    public function testAPageIsNotTakenForWhatIsNoText(string $declared): void
    {
        // THEN
        $this->expectException(FileNotAccepted::class);

        // WHEN
        self::check([], 1, $declared, 'text/html');
    }

    /** @param list<string> $types */
    #[DataProvider('mediaTypesThatAreNone')]
    public function testMediaTypesAreRefused(array $types, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        new MediaTypes(...array_map(static fn(string $type): MediaType => new MediaType($type), $types));
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function mediaTypesThatAreNone(): iterable
    {
        yield 'too many' => [self::mediaTypes(21), 'A file field names at most 20 media types.'];
        yield 'the same twice' => [['a/b', 'a/b'], 'Two media types are the same.'];
        yield 'one that is no media type' => [["a/b\n"], 'A media type is written like "application/pdf", in lowercase, and has at most 127 characters.'];
        yield 'one that is too long' => [['a/' . str_repeat('b', 126)], 'A media type is written like "application/pdf", in lowercase, and has at most 127 characters.'];
    }

    public function testMediaTypesAreCountedAndKeepTheirOrder(): void
    {
        // WHEN
        $types = new MediaTypes(...['b' => new MediaType('b/b'), 'a' => new MediaType('a/a')]);

        // THEN
        self::assertCount(2, $types);
        self::assertSame([0 => 'b/b', 1 => 'a/a'], array_map(static fn(MediaType $type): string => $type->value, iterator_to_array($types)));
    }

    /** @param array<string, mixed> $options */
    private static function check(array $options, int $size, string $declared, string $found): void
    {
        $field = self::firstOf(self::parse([self::field(['kind' => 'file'] + $options)])->fields);
        self::assertInstanceOf(FileField::class, $field);
        $field->check(new FileFacts(new FileName('a'), new MediaType($declared), new FileSize($size), new FileHash(str_repeat('0', 64))), new MediaType($found));
    }

    /** @return list<string> */
    private static function mediaTypes(int $count): array
    {
        return array_map(static fn(int $number): string => 'text/t' . $number, range(1, $count));
    }
}
