<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Field\Field;
use App\Domain\Types\TypeDefinitionParser;

final class DocumentedDefinitionTest extends DefinitionTestCase
{
    public function testTheDocumentedExampleIsAccepted(): void
    {
        // GIVEN
        self::assertSame(1, preg_match('/```json\n(.+?)```/s', self::documentation(), $example));

        // WHEN
        $definition = new TypeDefinitionParser()->parse($example[1]);

        // THEN
        self::assertSame('customer', $definition->name->value);
    }

    public function testTheDocumentListsExactlyTheKindsThereAre(): void
    {
        // GIVEN
        $section = explode("\n## ", self::documentation())[3];

        // WHEN
        preg_match_all('/^\| `(\w+)` \|/m', $section, $rows);

        // THEN
        self::assertSame(array_keys(Field::KINDS), $rows[1]);
    }

    private static function documentation(): string
    {
        $document = file_get_contents(\dirname(__DIR__, 3) . '/docs/type-definition.md');
        self::assertIsString($document);

        return $document;
    }
}
