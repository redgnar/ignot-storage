<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

final class ChoiceFieldTest extends FieldTestCase
{
    protected static function kind(): string
    {
        return 'choice';
    }

    public static function options(): iterable
    {
        yield 'options, in their order' => [['options' => ['b', '1', 'a']]];
        yield 'the shortest and the longest option' => [['options' => ['é', str_repeat('ż', 64)]]];
        yield 'the most options' => [['options' => array_map(strval(...), range(1, 200))]];
        yield 'an index' => [['options' => ['a'], 'filterable' => true]];
    }

    public static function refusedOptions(): iterable
    {
        yield 'nothing' => [[], ['options schema.required']];
        yield 'no options' => [['options' => []], ['options schema.minItems']];
        yield 'too many options' => [['options' => array_map(strval(...), range(0, 200))], ['options schema.maxItems']];
        yield 'one option twice' => [['options' => ['1', '01', '1']], ['options/2 definition.duplicate_option']];
        yield 'options that cannot be stored' => [
            ['options' => ['a', '', str_repeat('ż', 65), "a\0", "a\n"]],
            ['options/1 definition.option_not_valid', 'options/2 definition.option_not_valid', 'options/3 definition.option_not_valid', 'options/4 definition.option_not_valid'],
        ];
    }

    public static function values(): iterable
    {
        yield 'an option' => [['options' => ['a', 'b']], '"b"', 'b'];
        yield 'an option that looks like a number' => [['options' => ['01', '1']], '"1"', '1'];
    }

    public static function refusedValues(): iterable
    {
        yield 'another text' => [['options' => ['a', 'b']], '"c"', 'not one of the options'];
        yield 'an option in another case' => [['options' => ['a', 'b']], '"A"', 'not one of the options'];
        yield 'an equal number' => [['options' => ['1']], '"01"', 'not one of the options'];
        yield 'a text no option can be' => [['options' => ['a']], '""', 'An option has 1 to 64 characters'];
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'a number' => ['1'];
        yield 'a list' => ['["b"]'];
    }

    public function testARepeatedOptionNamesTheFirstOne(): void
    {
        // WHEN
        $refusal = self::assertRefused(
            ['/fields/0/options/2 definition.duplicate_option', '/fields/0/options/3 definition.duplicate_option'],
            self::document(['fields' => [self::field(['kind' => 'choice', 'options' => ['a', 'b', 'b', 'b']])]]),
        );

        // THEN
        self::assertSame('It is the same as option 1.', $refusal->findings->errors[1]->message);
    }
}
