<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\ObjectContentParser;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\TypeDefinitionParser;
use PHPUnit\Framework\TestCase;

final class DocumentedObjectTest extends TestCase
{
    public function testTheDocumentedObjectFitsTheDocumentedType(): void
    {
        // GIVEN
        $type = new TypeDefinitionParser()->parse(self::example('type-definition.md'));

        // WHEN
        $content = ObjectContentParser::parse($type->fields, self::example('writing-objects.md'));

        // THEN
        self::assertSame('1500.50', $content->valueOf(new FieldName('credit_limit'))?->value);
    }

    public function testTheDocumentedAnswerCanBeSentBack(): void
    {
        // GIVEN
        $type = new TypeDefinitionParser()->parse(self::example('type-definition.md'));
        $answer = json_decode(self::example('reading-objects.md'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsArray($answer['content']);

        // WHEN
        $content = ObjectContentParser::parse($type->fields, json_encode($answer['content'], \JSON_THROW_ON_ERROR));

        // THEN
        self::assertSame(array_map(static fn(Field $field): string => $field->name->value, iterator_to_array($type->fields)), array_keys($answer['content']));
        self::assertSame('1500.50', $content->valueOf(new FieldName('credit_limit'))?->value);
    }

    public function testTheDocumentListsExactlyTheKindsThereAre(): void
    {
        // WHEN
        preg_match_all('/^\| `([a-z_]+)` \|/m', self::read('writing-objects.md'), $rows);

        // THEN
        self::assertSame(array_keys(Field::KINDS), $rows[1]);
    }

    private static function example(string $document): string
    {
        self::assertSame(1, preg_match('/```json\n(.+?)```/s', self::read($document), $example));

        return $example[1];
    }

    private static function read(string $document): string
    {
        $text = file_get_contents(\dirname(__DIR__, 3) . '/docs/' . $document);
        self::assertIsString($text);

        return $text;
    }
}
