<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\Document\WritesDocuments;
use App\Domain\Objects\Exception\WritesNotValid;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectWrite;
use App\Domain\Objects\ObjectWrites;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WritesDocumentsTest extends TestCase
{
    private const string PUT = '{"put": {"type": "unit", "id": "%s", "content": {}}}';

    public function testWritesAreReadInTheirOrder(): void
    {
        // WHEN
        $writes = new WritesDocuments()->parse(\sprintf(
            '{"writes": [{"put": {"type": "unit", "id": "%s", "content": {"a": 1.0}, "expected_revision": 0}}, {"delete": {"type": "contract", "id": "%1$s", "expected_revision": 4}}, {"put": {"type": "contract", "id": "%2$s", "content": {}}}]}',
            self::id(1),
            self::id(2),
        ));

        // THEN
        self::assertSame(
            [['unit', self::id(1), ['a' => 1.0], 0], ['contract', self::id(1), null, 4], ['contract', self::id(2), [], null]],
            array_map(static fn(ObjectWrite $one): array => [$one->type->value, $one->id->value, $one->content === null ? null : (array) $one->content->raw(), $one->expected?->value], iterator_to_array($writes, false)),
        );
        self::assertSame(['contract', 'unit'], array_map(static fn(TypeName $name): string => $name->value, iterator_to_array($writes->types(), false)));
    }

    /** @param list<array{string, string}> $findings */
    #[DataProvider('refused')]
    public function testEverythingWrongIsNamedAtItsPlace(string $json, array $findings): void
    {
        try {
            // WHEN
            new WritesDocuments()->parse($json);
            self::fail('The writes were accepted.');
        } catch (WritesNotValid $refusal) {
            // THEN
            self::assertSame($findings, array_map(static fn(MappingError $one): array => [$one->pointer->toString(), $one->code], $refusal->findings->errors));
            self::assertSame(\sprintf('The writes are not valid: %d finding(s).', \count($findings)), $refusal->getMessage());
        }
    }

    /** @return iterable<string, array{string, list<array{string, string}>}> */
    public static function refused(): iterable
    {
        $put = static fn(int $number, string $type = 'unit'): string => \sprintf('{"put": {"type": "%s", "id": "%s", "content": {}}}', $type, self::id($number));
        $writes = static fn(string ...$all): string => '{"writes": [' . implode(', ', $all) . ']}';
        yield 'no JSON' => ['{', [['', 'source.malformed_json']]];
        yield 'not an object' => ['[]', [['', 'schema.type']]];
        yield 'nothing' => ['{}', [['/writes', 'schema.required']]];
        yield 'not a list' => ['{"writes": {"a": 1}}', [['/writes', 'schema.type']]];
        yield 'no write' => [$writes(), [['/writes', 'schema.minItems']]];
        yield 'something that is not a write' => [$writes($put(1), '7'), [['/writes/1', 'schema.type']]];
        yield 'a put that is not an object' => [$writes('{"put": 7}'), [['/writes/0/put', 'schema.type']]];
        yield 'one that does nothing, and one that does both' => [
            $writes('{}', \sprintf('{"put": {"type": "unit", "id": "%s", "content": {}}, "delete": {"type": "unit", "id": "%1$s"}}', self::id(1))),
            [['/writes/0', 'writes.not_one_write'], ['/writes/1', 'writes.not_one_write']],
        ];
        yield 'without a content, and with one that is not an object' => [
            $writes(\sprintf('{"put": {"type": "unit", "id": "%s"}}', self::id(1)), \sprintf('{"put": {"type": "unit", "id": "%s", "content": [1]}}', self::id(2))),
            [['/writes/0/put/content', 'writes.no_content'], ['/writes/1/put/content', 'writes.no_content']],
        ];
        yield 'an object that is named twice' => [
            $writes($put(1), $put(1, 'contract'), \sprintf('{"delete": {"type": "unit", "id": "%s"}}', self::id(1)), $put(1, 'contract')),
            [['/writes/2/delete/id', 'writes.repeated_object'], ['/writes/3/put/id', 'writes.repeated_object']],
        ];
    }

    public function testAnotherIdTypeOrMemberIsRefusedWhereItIs(): void
    {
        // GIVEN
        $json = \sprintf('{"writes": [%s, {"put": {"type": "A b", "id": "7", "content": {}, "expected_revision": -1}}, {"delete": {"type": "unit", "id": "%s", "content": {}}}]}', \sprintf(self::PUT, self::id(1)), self::id(2));

        try {
            // WHEN
            new WritesDocuments()->parse($json);
            self::fail('The writes were accepted.');
        } catch (WritesNotValid $refusal) {
            // THEN
            $pointers = array_map(static fn(MappingError $one): string => $one->pointer->toString(), $refusal->findings->errors);
            self::assertEqualsCanonicalizing(['/writes/1/put/type', '/writes/1/put/id', '/writes/1/put/expected_revision', '/writes/2/delete/content'], $pointers);
        }
    }

    public function testThereAreAThousandWritesAtMost(): void
    {
        // GIVEN
        $json = static fn(int $count): string => '{"writes": [' . implode(',', array_map(static fn(int $number): string => \sprintf(self::PUT, self::id($number)), range(1, $count))) . ']}';

        // THEN
        self::assertCount(1000, iterator_to_array(new WritesDocuments()->parse($json(1000))));
        $this->expectException(WritesNotValid::class);

        // WHEN
        new WritesDocuments()->parse($json(1001));
    }

    public function testThereAreAHundredThousandValuesAtMostWhateverTheyAreAbout(): void
    {
        // GIVEN
        // The brackets and the commas around the lists count too.
        $json = static fn(int $values): string => \sprintf(
            '{"writes": [{"put": {"type": "unit", "id": "%s", "content": {"tags": [%s]}}}, {"put": {"type": "unit", "id": "%s", "content": {"tags": [%s]}}}, {"put": {"type": "unit", "id": "%s", "content": {"tags": [%s]}}}]}',
            self::id(1),
            implode(',', array_fill(0, 40_000, '0')),
            self::id(2),
            implode(',', array_fill(0, 40_000, '0')),
            self::id(3),
            implode(',', array_fill(0, $values, '0')),
        );

        // THEN
        self::assertCount(3, iterator_to_array(new WritesDocuments()->parse($json(19_981))));

        try {
            // WHEN
            new WritesDocuments()->parse($json(19_982));
            self::fail('The writes were accepted.');
        } catch (WritesNotValid $refusal) {
            // THEN
            self::assertSame([['', 'object.too_many_values']], array_map(static fn(MappingError $one): array => [$one->pointer->toString(), $one->code], $refusal->findings->errors));
            self::assertStringContainsString('at most 100000 values', $refusal->findings->errors[0]->message);
        }
    }

    public function testNoContentHasMoreValuesThanItCouldHaveAlone(): void
    {
        // GIVEN
        $json = static fn(int $values): string => \sprintf(
            '{"writes": [{"put": {"type": "unit", "id": "%s", "content": {"tags": ["\"", "{"]}}}, {"put": {"type": "unit", "id": "%s", "content": {"tags": [%s]}}}]}',
            self::id(1),
            self::id(2),
            implode(',', array_fill(0, $values, '0')),
        );

        // THEN
        self::assertCount(2, iterator_to_array(new WritesDocuments()->parse($json(49_999))));

        try {
            // WHEN
            new WritesDocuments()->parse($json(50_000));
            self::fail('The writes were accepted.');
        } catch (WritesNotValid $refusal) {
            // THEN
            self::assertSame([['/writes/1/put/content', 'object.too_many_values']], array_map(static fn(MappingError $one): array => [$one->pointer->toString(), $one->code], $refusal->findings->errors));
        }
    }

    public function testNoMoreThanAThousandFindingsAreNamed(): void
    {
        // GIVEN
        // Each of them has two, except the first: the same object again, and no content.
        $json = '{"writes": [' . implode(',', array_fill(0, 600, \sprintf('{"put": {"type": "unit", "id": "%s"}}', self::id(1)))) . ']}';

        try {
            // WHEN
            new WritesDocuments()->parse($json);
            self::fail('The writes were accepted.');
        } catch (WritesNotValid $refusal) {
            // THEN
            self::assertCount(1000, $refusal->findings);
            self::assertSame('/writes/0/put/content', $refusal->findings->errors[0]->pointer->toString());
        }
    }

    public function testWritesHaveToBeAThousandAtMostAndEachObjectOnce(): void
    {
        // GIVEN
        $delete = static fn(int $number): ObjectWrite => ObjectWrite::delete(new TypeName('unit'), new ObjectId(self::id($number)));
        $refused = 0;

        // WHEN
        foreach ([[], array_map($delete, range(1, 1001)), [$delete(1), $delete(1)]] as $writes) {
            try {
                new ObjectWrites(...$writes);
            } catch (ValueNotValid) {
                ++$refused;
            }
        }

        // THEN
        self::assertSame(3, $refused);
        self::assertCount(1000, iterator_to_array(new ObjectWrites(...array_map($delete, range(1, 1000)))));
        self::assertSame([0, 1], array_keys(iterator_to_array(new ObjectWrites(...['b' => $delete(1), 'a' => $delete(2)]))));
        self::assertCount(1, iterator_to_array(new ObjectWrites($delete(1))));
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }
}
