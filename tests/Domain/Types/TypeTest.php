<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Lookup;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeState;

final class TypeTest extends DefinitionTestCase
{
    public function testANewTypeIsNotActiveYet(): void
    {
        // WHEN
        $type = self::type(['01']);

        // THEN
        self::assertSame(TypeState::Creating, $type->state);
        self::assertFalse($type->isActive());
        self::assertSame('1.0', $type->version->toString());
    }

    public function testATypeThatIsNotActiveTakesAnotherDefinition(): void
    {
        // GIVEN
        $type = self::type(['01']);
        $other = self::parse([self::choice(['1'])]);

        // WHEN
        $type->redefine($other);

        // THEN
        self::assertSame($other, $type->definition);
        self::assertFalse($type->isActive());
    }

    public function testAnActiveTypeTakesTheSameDefinition(): void
    {
        // GIVEN
        $type = self::type(['01']);
        $type->activate();

        // WHEN
        $type->redefine(self::parse([self::choice(['01'])]));

        // THEN
        self::assertTrue($type->isActive());
    }

    public function testAnActiveTypeRefusesADifferentDefinition(): void
    {
        // GIVEN
        $type = self::type(['01']);
        $type->activate();

        // THEN
        $this->expectExceptionObject(new TypeAlreadyDefined('The type "customer" already exists with a different definition.'));

        // WHEN
        $type->redefine(self::parse([self::choice(['1'])]));
    }

    public function testWhatSomebodySeesOfItHasTheLookupsTheyCanUse(): void
    {
        // GIVEN
        $members = ['kind' => 'integer', 'filterable' => true];
        $definition = new TypeDefinitionParser()->parse(self::document([
            'versioned' => true,
            'audited' => true,
            'erasable' => true,
            'fields' => array_map(static fn(string $name): \stdClass => self::field(['name' => $name] + $members), ['a', 'b', 'c', 'd']),
            'lookups' => [['equal' => ['a', 'b']], ['equal' => ['a'], 'sort' => 'c'], ['equal' => ['b'], 'sort' => 'a'], ['equal' => ['b', 'd']]],
        ]));
        $type = Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99'), $definition, new \DateTimeImmutable('2026-12-29'));
        $type->activate();
        [$a, $b, $c] = iterator_to_array($definition->fields);
        self::assertInstanceOf(SimpleField::class, $c);

        // WHEN
        $seen = $type->showing(new Fields($a, $b, new MaskedField($c)));

        // THEN
        self::assertSame(['["a","b"]', '["b","a"]'], array_map(static fn(Lookup $lookup): string => json_encode(array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($lookup->fields(), false)), \JSON_THROW_ON_ERROR), iterator_to_array($seen->definition->lookups)));
        self::assertSame([$type->id, $type->version, $type->state, $type->createdAt], [$seen->id, $seen->version, $seen->state, $seen->createdAt]);
        self::assertSame([3, true, true, true, $definition->name, $definition->description], [\count($seen->definition->fields), $seen->definition->versioned, $seen->definition->audited, $seen->definition->erasable, $seen->definition->name, $seen->definition->description]);
        self::assertCount(4, $type->definition->fields);
    }

    /** @param list<string> $options */
    private static function type(array $options): Type
    {
        return Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99'), self::parse([self::choice($options)]), new \DateTimeImmutable('2026-12-29'));
    }

    /** @param list<string> $options */
    private static function choice(array $options): \stdClass
    {
        return self::field(['kind' => 'choice', 'options' => $options]);
    }
}
