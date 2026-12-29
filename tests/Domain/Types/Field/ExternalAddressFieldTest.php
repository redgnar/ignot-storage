<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

final class ExternalAddressFieldTest extends FieldTestCase
{
    protected static function kind(): string
    {
        return 'external_address';
    }

    public static function options(): iterable
    {
        yield 'nothing' => [[]];
        yield 'a value in every object' => [['required' => true]];
    }

    public static function refusedOptions(): iterable
    {
        yield 'an index' => [['filterable' => true], ['filterable definition.not_filterable']];
        yield 'a length' => [['max_length' => 5], ['max_length schema.additionalProperties']];
    }

    public static function values(): iterable
    {
        foreach (['HTTPS://example.com', 'http://example.com:80/ą?q=1#x', 'http://example.com?q', 'https://a/' . str_repeat('ą', 2038)] as $address) {
            yield substr($address, 0, 30) => [[], '"' . $address . '"', $address];
        }
    }

    public static function refusedValues(): iterable
    {
        foreach ([
            'example.com', 'ftp://example.com', 'javascript:alert(1)//http://a', 'https://', 'https:///path', 'https://a b', "https://a/\u{A0}",
            'https://a/\n', ' https://a', 'https://a/' . str_repeat('ą', 2039),
        ] as $address) {
            yield substr($address, 0, 30) => [[], '"' . $address . '"', 'An address starts with'];
        }
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'an object' => ['{"href": "https://example.com"}'];
    }

    public function testTheRefusedIndexIsTheInputOfItsFinding(): void
    {
        // WHEN
        $refusal = self::assertRefused(
            ['/fields/0/filterable definition.not_filterable'],
            self::document(['fields' => [self::field(['kind' => 'external_address', 'filterable' => true])]]),
        );

        // THEN
        self::assertTrue($refusal->findings->errors[0]->input);
    }
}
