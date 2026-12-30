<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Types\Field\ReferenceField;

final class ReferenceFieldTest extends FieldTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    protected static function kind(): string
    {
        return 'reference';
    }

    public static function options(): iterable
    {
        yield 'a target' => [['to' => 'order']];
        yield 'a value in every object' => [['to' => 'order', 'required' => true]];
        yield 'the rule it has anyway' => [['to' => 'order', 'on_delete' => 'refuse'], ['to' => 'order']];
        yield 'a reference that can be lost' => [['to' => 'order', 'on_delete' => 'clear']];
        yield 'an owner' => [['to' => 'order', 'on_delete' => 'cascade', 'required' => true]];
        yield 'the index it has anyway' => [['to' => 'order', 'filterable' => true], ['to' => 'order']];
    }

    public static function refusedOptions(): iterable
    {
        yield 'no target' => [[], ['to schema.required']];
        yield 'a target that is no name' => [['to' => 'Order'], ['to schema.pattern']];
        yield 'a rule nobody knows' => [['to' => 'order', 'on_delete' => 'ignore'], ['on_delete schema.enum']];
        yield 'a required value that can be lost' => [['to' => 'order', 'on_delete' => 'clear', 'required' => true], ['on_delete definition.clear_not_possible']];
        yield 'an owner some have not' => [['to' => 'order', 'on_delete' => 'cascade'], ['on_delete definition.cascade_not_possible']];
        yield 'a target with a version' => [['to' => 'order_v1'], ['to definition.unknown_type']];
    }

    public static function values(): iterable
    {
        yield 'an id' => [['to' => 'order'], '"' . self::ID . '"', self::ID];
        yield 'an id in capitals' => [['to' => 'order'], '"' . strtoupper(self::ID) . '"', self::ID];
        yield 'an address' => [['to' => 'order'], '"/objects/order/' . self::ID . '"', self::ID];
    }

    public static function refusedValues(): iterable
    {
        foreach (['', 'x', '2a6d5e8f-0b11-4f10-9c44-0195c1a27b3e', '/objects/customer/' . self::ID, 'objects/order/' . self::ID, '/objects/order/' . self::ID . '/', '/objects/order/'] as $value) {
            yield '"' . $value . '"' => [['to' => 'order'], '"' . $value . '"', 'of the type "order", which is a UUID of version 7, or its address, /objects/order/{id}'];
        }
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'a number' => ['1'];
        yield 'an object' => ['{"id": "' . self::ID . '"}'];
    }

    public function testItIsAlwaysFilterable(): void
    {
        // GIVEN
        $references = static fn(int $count): array => array_map(static fn(int $number): \stdClass => self::field(['name' => 'r' . $number, 'kind' => 'reference', 'to' => 'order']), range(1, $count));

        // WHEN
        $definition = self::parse($references(32));
        $refusal = self::assertRefused(['/fields/32/kind definition.too_many_filterable'], self::document(['fields' => $references(33)]));

        // THEN
        self::assertContainsOnlyInstancesOf(ReferenceField::class, $definition->fields);
        self::assertSame('reference', $refusal->findings->errors[0]->input);
        self::assertStringContainsString('every reference is', $refusal->findings->errors[0]->message);
    }

    public function testItCannotDoWithoutItsIndex(): void
    {
        // WHEN
        $refusal = self::assertRefused(['/fields/0/filterable definition.always_filterable'], self::document(['fields' => [self::field(['kind' => 'reference', 'to' => 'order', 'filterable' => false])]]));

        // THEN
        self::assertFalse($refusal->findings->errors[0]->input);
    }

    public function testItTakesItsLengthFromTheFilterableTexts(): void
    {
        // GIVEN
        $reference = self::field(['name' => 'r', 'kind' => 'reference', 'to' => 'order']);
        $texts = array_map(static fn(int $number): \stdClass => self::field(['name' => 'f' . $number, 'max_length' => 244, 'filterable' => true]), range(1, 6));

        // THEN
        self::assertCount(7, self::parse([$reference, ...$texts])->fields);
        self::assertRefused(['/fields definition.too_much_filterable_text'], self::document(['fields' => [$reference, ...$texts, self::field(['name' => 'one', 'max_length' => 1, 'filterable' => true])]]));
    }
}
