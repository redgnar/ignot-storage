<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\ChoiceOptions;
use App\Domain\Types\Field\Classification;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\TypeDefinition;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CollectionsTest extends DefinitionTestCase
{
    /** @param list<Field> $fields */
    #[DataProvider('acceptedFields')]
    public function testItKeepsFieldsInOrder(array $fields): void
    {
        // WHEN
        $collection = new Fields(...$fields);

        // THEN
        self::assertSame($fields, iterator_to_array($collection));
        self::assertCount(\count($fields), $collection);
    }

    /** @return iterable<string, array{list<Field>}> */
    public static function acceptedFields(): iterable
    {
        yield 'as many as allowed' => [self::integers(100, 32)];
        yield 'as many structures as allowed, and masked fields' => [[...array_map(static fn(int $number): StructureField => new StructureField(new FieldName('s' . $number), new Classification('public'), new Description('A field.'), new Fields(...self::integers(1, 0))), range(1, 10)), ...array_map(static fn(int $number): MaskedField => new MaskedField(new IntegerField(new FieldName('m' . $number), new Classification('public'), new Description('A field.'))), range(1, 11))]];
        yield 'as much filterable text as allowed' => [[...self::texts(5), self::choice(), self::text('last', 161), self::text('plain', 1000, false)]];
    }

    /** @param list<Field> $fields */
    #[DataProvider('refusedFields')]
    public function testItRefusesFieldsThatCannotBeTogether(array $fields, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        new Fields(...$fields);
    }

    /** @return iterable<string, array{list<Field>, string}> */
    public static function refusedFields(): iterable
    {
        yield 'none' => [[], 'A type has 1 to 100 fields.'];
        yield 'too many' => [self::integers(101, 0), 'A type has 1 to 100 fields.'];
        yield 'two of one name' => [[...self::integers(2, 0), ...self::integers(1, 0)], 'Two fields have the same name.'];
        yield 'too many filterable' => [self::integers(33, 33), 'At most 32 fields can be filterable.'];
        yield 'too many searchable' => [self::searchable(33), 'At most 32 fields can be searchable.'];
        yield 'too much filterable text' => [[...self::texts(5), self::choice(), self::text('last', 162), ...self::integers(1, 1)], 'Filterable fields can have 1500 characters together.'];
    }

    public function testItKeepsOptionsInOrder(): void
    {
        // GIVEN
        $options = self::options(200);

        // WHEN
        $collection = new ChoiceOptions(...$options);

        // THEN
        self::assertSame($options, iterator_to_array($collection));
        self::assertCount(200, $collection);
    }

    public function testAsManyAsAllowedAreSearchable(): void
    {
        self::assertCount(33, new Fields(new TextField(new FieldName('plain'), new Classification('public'), new Description('A field.')), ...self::searchable(32)));
    }

    public function testASearchableTextIsNotLong(): void
    {
        $this->expectExceptionObject(new ValueNotValid('A searchable text has at most 255 characters.'));

        new TextField(new FieldName('a'), new Classification('public'), new Description('A field.'), maxLength: new TextMaxLength(256), searchable: true);
    }

    /** @return list<Field> */
    private static function searchable(int $count): array
    {
        return array_map(static fn(int $number): Field => new TextField(
            new FieldName('s' . $number),
            new Classification('public'),
            new Description('A field.'),
            maxLength: new TextMaxLength(255),
            searchable: true,
        ), range(1, $count));
    }

    /** @param list<ChoiceOption> $options */
    #[DataProvider('refusedOptions')]
    public function testItRefusesOptionsThatCannotBeTogether(array $options, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        new ChoiceOptions(...$options);
    }

    /** @return iterable<string, array{list<ChoiceOption>, string}> */
    public static function refusedOptions(): iterable
    {
        yield 'none' => [[], 'A choice has 1 to 200 options.'];
        yield 'too many' => [self::options(201), 'A choice has 1 to 200 options.'];
        yield 'one twice' => [[...self::options(2), new ChoiceOption('1')], 'Two options are the same.'];
    }

    public function testACollectionIsAListHoweverItWasBuilt(): void
    {
        // GIVEN
        $field = self::choice();
        $option = new ChoiceOption('a');

        // WHEN
        $fields = new Fields(...['named' => $field]);
        $options = new ChoiceOptions(...['named' => $option]);

        // THEN
        self::assertSame([[$field], [$option]], [iterator_to_array($fields), iterator_to_array($options)]);
    }

    public function testADefinitionThatUsesAValueTwiceEqualsOneWithTwoEqualValues(): void
    {
        // GIVEN
        $shared = new Classification('public');
        $description = new Description('A field.');
        $read = self::parse([self::field(['name' => 'a', 'kind' => 'integer']), self::field(['name' => 'b', 'kind' => 'integer'])]);

        // WHEN
        $built = new TypeDefinition($read->name, $read->description, new Fields(
            new IntegerField(new FieldName('a'), $shared, $description),
            new IntegerField(new FieldName('b'), $shared, $description),
        ));

        // THEN
        self::assertTrue($built->equals($read));
    }

    /** @return list<Field> */
    private static function integers(int $count, int $filterable): array
    {
        return array_map(static fn(int $number): Field => new IntegerField(
            new FieldName('f' . $number),
            new Classification('public'),
            new Description('A field.'),
            filterable: $number <= $filterable,
        ), range(1, $count));
    }

    /** @return list<Field> */
    private static function texts(int $count): array
    {
        return array_map(static fn(int $number): Field => self::text('t' . $number, 255), range(1, $count));
    }

    private static function text(string $name, int $length, bool $filterable = true): Field
    {
        $field = self::firstOf(self::parse([self::field(['name' => $name, 'max_length' => $length, 'filterable' => $filterable])])->fields);
        self::assertInstanceOf(TextField::class, $field);

        return $field;
    }

    private static function choice(): Field
    {
        $field = self::firstOf(self::parse([self::field(['name' => 'choice', 'kind' => 'choice', 'options' => ['a'], 'filterable' => true])])->fields);
        self::assertInstanceOf(ChoiceField::class, $field);

        return $field;
    }

    /** @return list<ChoiceOption> */
    private static function options(int $count): array
    {
        return array_map(static fn(int $number): ChoiceOption => new ChoiceOption((string) $number), range(1, $count));
    }
}
