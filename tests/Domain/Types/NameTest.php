<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Name;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameTest extends TestCase
{
    #[DataProvider('accepted')]
    public function testItKeepsAValidName(string $value): void
    {
        // WHEN
        $name = new Name($value);

        // THEN
        self::assertSame($value, $name->value);
    }

    /** @return iterable<string, array{string}> */
    public static function accepted(): iterable
    {
        yield 'one letter' => ['a'];
        yield 'letters, digits and underscores' => ['order_2_item'];
        yield 'the longest' => [str_repeat('a', 24)];
    }

    #[DataProvider('refused')]
    public function testItRefusesWhatCannotBePartOfAnIdentifier(string $value): void
    {
        // THEN
        $this->expectExceptionObject(new NameNotValid(\sprintf(
            '"%s" is not a valid name: a lowercase letter, then lowercase letters, digits or underscores, at most 24 characters.',
            $value,
        )));

        // WHEN
        new Name($value);
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'empty' => [''];
        yield 'one character too long' => [str_repeat('a', 25)];
        yield 'uppercase' => ['Order'];
        yield 'uppercase inside' => ['orderItem'];
        yield 'leading digit' => ['2nd'];
        yield 'leading underscore' => ['_order'];
        yield 'a letter outside ASCII' => ['zamówienie'];
        yield 'a quote' => ['order"'];
        yield 'a trailing newline' => ["order\n"];
    }
}
