<?php

declare(strict_types=1);

namespace App\Tests\Domain\Files;

use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\ObjectFile;
use App\Domain\Files\ObjectFiles;
use App\Domain\Objects\ObjectContentParser;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class ObjectFilesTest extends DefinitionTestCase
{
    public function testEveryFileIsFoundWhereverItIs(): void
    {
        // GIVEN
        $file = static fn(string $name): \stdClass => self::field(['name' => $name, 'kind' => 'file']);
        $fields = self::parse([
            self::field(['name' => 'note']),
            $file('scan'),
            $file('empty'),
            self::field(['name' => 'cover', 'kind' => 'structure', 'fields' => [self::field([]), $file('photo')]]),
            self::field(['name' => 'back', 'kind' => 'structure', 'fields' => [$file('photo')]]),
            self::field(['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::field([]), $file('photo')]]]),
            self::field(['name' => 'pages', 'kind' => 'list', 'of' => ['kind' => 'file']]),
            self::field(['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text']]),
        ])->fields;

        // WHEN
        $files = ObjectFiles::in($fields, ObjectContentParser::parse($fields, strtr(
            '{"note": "x", "scan": "4", "cover": {"photo": "2"}, "items": [{"photo": "3"}, {"status": "x"}, {"photo": "1"}], "pages": ["5", "4"], "tags": ["a"]}',
            array_combine(['"1"', '"2"', '"3"', '"4"', '"5"'], array_map(static fn(int $number): string => '"' . self::id($number)->value . '"', range(1, 5))),
        )));

        // THEN
        self::assertSame(
            ['/scan scan 4', '/cover/photo cover.photo 2', '/items/0/photo items.photo 3', '/items/2/photo items.photo 1', '/pages/0 pages 5', '/pages/1 pages 4'],
            array_map(static fn(ObjectFile $one): string => \sprintf('%s %s %s', $one->at->toString(), $one->field->value, substr($one->id->value, -1)), iterator_to_array($files)),
        );
        self::assertEquals(array_map(self::id(...), range(1, 5)), iterator_to_array($files->ids()));
        self::assertCount(5, $files->ids());
    }

    /** @param array<string, mixed> $field */
    #[TestWith([['kind' => 'file'], true])]
    #[TestWith([['kind' => 'list', 'of' => ['kind' => 'file']], true])]
    #[TestWith([['kind' => 'text'], false])]
    #[TestWith([['kind' => 'list', 'of' => ['kind' => 'text']], false])]
    public function testATypeHasFilesWhenOneOfItsFieldsHas(array $field, bool $has): void
    {
        // GIVEN
        $inside = self::field(['name' => 'inside'] + $field);

        // THEN
        self::assertSame($has, self::parse([self::field([]), $inside])->fields->haveFiles());

        if ($field['kind'] !== 'list') {
            self::assertSame($has, self::parse([self::field(['kind' => 'structure', 'fields' => [self::field([]), $inside]])])->fields->haveFiles());
            self::assertSame($has, self::parse([self::field(['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::field([]), $inside]]])])->fields->haveFiles());
        }
    }

    public function testIdsCanBeTakenOutOfOthers(): void
    {
        // WHEN
        $left = new FileIds(self::id(3), self::id(1), self::id(2))->without(new FileIds(self::id(1), self::id(4)));

        // THEN
        self::assertEquals([self::id(2), self::id(3)], iterator_to_array($left));
    }

    private static function id(int $number): FileId
    {
        return new FileId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number));
    }
}
