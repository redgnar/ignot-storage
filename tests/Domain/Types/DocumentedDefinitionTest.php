<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Change\DifferenceKind;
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

    public function testTheDocumentSaysHowEachDifferenceIsMade(): void
    {
        // GIVEN
        $documented = [
            'a new field, structure' => DifferenceKind::Field,
            'wider limits' => DifferenceKind::WiderLimit,
            '`required` taken away' => DifferenceKind::Optional,
            '`filterable`' => DifferenceKind::Filterable,
            '`searchable`' => DifferenceKind::Searchable,
            'another description' => DifferenceKind::Description,
            'another classification' => DifferenceKind::Classification,
            'another order' => DifferenceKind::Order,
            'other [lookups]' => DifferenceKind::Lookups,
            'other [`unique`]' => DifferenceKind::Unique,
            'a new field that is required' => DifferenceKind::RequiredField,
            'a field that goes' => DifferenceKind::Removal,
            'another `kind`' => DifferenceKind::Kind,
            '`required` added' => DifferenceKind::Required,
            'narrower limits' => DifferenceKind::NarrowerLimit,
            'another `precision`' => DifferenceKind::Digits,
            'another `to`' => DifferenceKind::Target,
            'another `on_delete`' => DifferenceKind::OnDelete,
            '`versioned`' => DifferenceKind::Option,
        ];

        // WHEN
        preg_match_all('/^\| (.+) \| (in place|needs a migration) \|$/m', self::documentation(), $rows, \PREG_SET_ORDER);

        // THEN
        self::assertSameSize($documented, $rows);
        self::assertEqualsCanonicalizing(array_column(DifferenceKind::cases(), 'name'), array_column($documented, 'name'));

        foreach (array_keys($documented) as $place => $words) {
            self::assertStringStartsWith($words, $rows[$place][1]);
            self::assertSame($documented[$words]->needsMigration(), $rows[$place][2] === 'needs a migration', $words);
        }
    }

    private static function documentation(): string
    {
        $document = file_get_contents(\dirname(__DIR__, 3) . '/docs/type-definition.md');
        self::assertIsString($document);

        return $document;
    }
}
