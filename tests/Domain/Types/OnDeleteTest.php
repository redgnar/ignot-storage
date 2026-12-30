<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\Classification;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeName;
use PHPUnit\Framework\Attributes\DataProvider;

final class OnDeleteTest extends DefinitionTestCase
{
    private const array CASCADE = ['name' => 'owner', 'kind' => 'reference', 'to' => 'order', 'on_delete' => 'cascade', 'required' => true];

    private const array CLEAR = ['name' => 'last', 'kind' => 'reference', 'to' => 'order', 'on_delete' => 'clear'];

    /** @param array<string, mixed> $field */
    #[DataProvider('clearedInside')]
    public function testAReferenceCanBeClearedWhereSomethingIsLeft(array $field): void
    {
        self::assertCount(1, self::parse([self::field($field)])->fields);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function clearedInside(): iterable
    {
        $alone = [self::field(self::CLEAR)];
        $beside = [self::field(self::CLEAR), self::field(['required' => true])];

        yield 'an optional structure' => [['kind' => 'structure', 'fields' => $alone]];
        yield 'a required structure with another required field' => [['kind' => 'structure', 'required' => true, 'fields' => $beside]];
        yield 'nothing to clear' => [['kind' => 'structure', 'required' => true, 'fields' => [self::field(['name' => 'last', 'kind' => 'reference', 'to' => 'order'])]]];
        yield 'an optional list' => [['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => $alone]]];
        yield 'a required list with another required field' => [['kind' => 'list', 'required' => true, 'of' => ['kind' => 'structure', 'fields' => $beside]]];
        yield 'an optional list of references' => [['kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'order', 'on_delete' => 'clear']]];
    }

    /**
     * @param list<string> $expected
     * @param list<array<string, mixed>> $fields
     */
    #[DataProvider('refused')]
    public function testARuleThatCannotBeKeptIsRefused(array $expected, array $fields): void
    {
        self::assertRefused($expected, self::document(['fields' => array_map(self::field(...), $fields)]));
    }

    /** @return iterable<string, array{list<string>, list<array<string, mixed>>}> */
    public static function refused(): iterable
    {
        $optional = self::field(['name' => 'other']);
        $of = ['kind' => 'reference', 'to' => 'order'];

        yield 'two owners' => [
            ['/fields/1/on_delete definition.cascade_not_possible'],
            [self::CASCADE, ['name' => 'second'] + self::CASCADE, ['name' => 'third'] + self::CASCADE],
        ];
        yield 'an owner in a structure' => [
            ['/fields/0/fields/1/on_delete definition.cascade_not_possible'],
            [['kind' => 'structure', 'fields' => [$optional, self::field(self::CASCADE)]]],
        ];
        yield 'an owner in a list' => [
            ['/fields/0/of/fields/0/on_delete definition.cascade_not_possible'],
            [['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::field(self::CASCADE)]]]],
        ];
        yield 'a list of owners' => [
            ['/fields/0/of/on_delete definition.cascade_not_possible'],
            [['kind' => 'list', 'of' => $of + ['on_delete' => 'cascade']]],
        ];
        yield 'a required field in a structure' => [
            ['/fields/0/fields/0/on_delete definition.clear_not_possible'],
            [['kind' => 'structure', 'fields' => [self::field(['required' => true] + self::CLEAR)]]],
        ];
        yield 'a required structure that could be empty' => [
            ['/fields/0/fields/1/on_delete definition.clear_not_possible'],
            [['kind' => 'structure', 'required' => true, 'fields' => [$optional, self::field(self::CLEAR)]]],
        ];
        yield 'a required list of structures that could be empty' => [
            ['/fields/0/of/fields/0/on_delete definition.clear_not_possible'],
            [['kind' => 'list', 'required' => true, 'of' => ['kind' => 'structure', 'fields' => [self::field(self::CLEAR), $optional]]]],
        ];
        yield 'a required list that could be empty' => [
            ['/fields/0/of/on_delete definition.clear_not_possible'],
            [['kind' => 'list', 'required' => true, 'of' => $of + ['on_delete' => 'clear']]],
        ];
    }

    /** @param \Closure(): object $build */
    #[DataProvider('notBuilt')]
    public function testTheFieldsKeepTheRulesThemselves(string $message, \Closure $build): void
    {
        // THEN
        $this->expectException(ValueNotValid::class);
        $this->expectExceptionMessage($message);

        // WHEN
        $build();
    }

    /** @return iterable<string, array{string, \Closure(): object}> */
    public static function notBuilt(): iterable
    {
        yield 'a required reference that can be cleared' => ['can be cleared is optional', static fn(): object => self::reference('a', OnDelete::Clear, true)];
        yield 'an optional owner' => ['cascades is required', static fn(): object => self::reference('a', OnDelete::Cascade, false)];
        yield 'two owners' => ['one other object only', static fn(): object => new Fields(self::reference('a', OnDelete::Cascade, true), self::reference('b', OnDelete::Cascade, true))];
        yield 'an owner in a structure' => ['Only a field of the object itself', static fn(): object => self::structure(false, self::reference('a', OnDelete::Cascade, true))];
        yield 'a list of owners' => ['Only a field of the object itself', static fn(): object => self::listOf(false, self::reference('a', OnDelete::Cascade, true))];
        yield 'a required structure that could be empty' => ['leave a required value empty', static fn(): object => self::structure(true, self::flag(false), self::reference('a', OnDelete::Clear, false))];
        yield 'a required list that could be empty' => ['leave a required value empty', static fn(): object => self::listOf(true, self::structure(false, self::reference('a', OnDelete::Clear, false)))];
    }

    public function testOnlyAReferenceThatCascadesIsAnOwner(): void
    {
        // GIVEN
        $owner = self::reference('a', OnDelete::Cascade, true);

        // THEN
        self::assertSame($owner, new Fields(self::flag(true), self::reference('b', OnDelete::Refuse, true), $owner)->owner());
        self::assertNull(new Fields(self::flag(true), self::reference('b', OnDelete::Clear, false))->owner());
        self::assertTrue(self::structure(true, self::flag(true), self::reference('a', OnDelete::Clear, false))->required);
    }

    private static function reference(string $name, OnDelete $onDelete, bool $required): ReferenceField
    {
        return new ReferenceField(new FieldName($name), new Classification('public'), new Description('A field.'), new TypeName('order'), $required, onDelete: $onDelete);
    }

    private static function flag(bool $required): BooleanField
    {
        return new BooleanField(new FieldName('flag'), new Classification('public'), new Description('A field.'), $required);
    }

    private static function structure(bool $required, BooleanField|ReferenceField ...$fields): StructureField
    {
        return new StructureField(new FieldName('part'), new Classification('public'), new Description('A field.'), new Fields(...$fields), $required);
    }

    private static function listOf(bool $required, ReferenceField|StructureField $of): ListField
    {
        return new ListField(new FieldName('several'), new Classification('public'), new Description('A field.'), $of, $required);
    }
}
