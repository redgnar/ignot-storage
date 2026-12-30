<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\TypeDefinitionParser;
use App\Tests\Domain\Types\DefinitionTestCase;
use Ingot\Error\MappingFailed;
use Ingot\Source;
use Ingot\Tree\JsonNode;
use PHPUnit\Framework\Attributes\DataProvider;

/** What every kind of simple field is asked; the answers are in the test of each kind. */
abstract class FieldTestCase extends DefinitionTestCase
{
    abstract protected static function kind(): string;

    /** @return iterable<string, array{0: array<string, mixed>, 1?: array<string, mixed>}> options, and how they are written back when not the same */
    abstract public static function options(): iterable;

    /** @return iterable<string, array{array<string, mixed>, list<string>}> options, and the member and the code of each finding */
    abstract public static function refusedOptions(): iterable;

    /** @return iterable<string, array{array<string, mixed>, string, string|int|bool}> options, a value in JSON, and what is kept of it */
    abstract public static function values(): iterable;

    /** @return iterable<string, array{array<string, mixed>, string, string}> options, a value in JSON, and a part of the message */
    abstract public static function refusedValues(): iterable;

    /** @return iterable<string, array{string}> values in JSON */
    abstract public static function valuesOfAnotherType(): iterable;

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed>|null $written
     */
    #[DataProvider('options')]
    public function testItCanBeDefinedWith(array $options, ?array $written = null): void
    {
        // GIVEN
        $definition = self::parse([self::field(['kind' => static::kind()] + $options)]);

        // WHEN
        $document = json_decode(new TypeDefinitionParser()->write($definition), true, flags: \JSON_THROW_ON_ERROR);

        // THEN
        self::assertInstanceOf(Field::KINDS[static::kind()], self::firstOf($definition->fields));
        $common = ['kind' => static::kind(), 'name' => 'status', 'classification' => 'public', 'description' => 'A field.'];
        self::assertIsArray($document);
        self::assertEquals([$common + ($written ?? $options)], $document['fields']);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $expected
     */
    #[DataProvider('refusedOptions')]
    public function testItCannotBeDefinedWith(array $options, array $expected): void
    {
        self::assertRefused(
            array_map(static fn(string $finding): string => '/fields/0/' . $finding, $expected),
            self::document(['fields' => [self::field(['kind' => static::kind()] + $options)]]),
        );
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('values')]
    public function testItTakes(array $options, string $json, string|int|bool $kept): void
    {
        // GIVEN
        $field = self::defined($options);

        // WHEN
        $value = $field->read(JsonNode::of(Source::json($json)));
        $again = $field->read(JsonNode::of(Source::json(json_encode($value->toJson(), \JSON_THROW_ON_ERROR))));

        // THEN
        self::assertSame($kept, $value->value);
        self::assertSame($kept, $again->value);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('refusals')]
    public function testItDoesNotTake(array $options, string $json, string $why): void
    {
        // GIVEN
        $field = self::defined($options);

        try {
            // WHEN
            $field->read(JsonNode::of(Source::json($json)));
            self::fail('The value was accepted.');
        } catch (MappingFailed|ValueNotValid $refusal) {
            // THEN
            self::assertStringContainsString($why, $refusal->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    final public static function refusals(): iterable
    {
        yield from static::refusedValues();

        foreach (static::valuesOfAnotherType() as $name => [$json]) {
            yield 'another type: ' . $name => [self::firstOf(static::options())[0], $json, 'mapping.type'];
        }
    }

    /** @param array<string, mixed> $options */
    private static function defined(array $options): SimpleField
    {
        $field = self::firstOf(self::parse([self::field(['kind' => static::kind()] + $options)])->fields);
        self::assertInstanceOf(SimpleField::class, $field);

        return $field;
    }
}
