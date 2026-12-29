<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Field\Classification;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\TypeName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameTest extends TestCase
{
    #[DataProvider('accepted')]
    public function testItKeepsAValidName(string $value): void
    {
        // WHEN
        $name = new TypeName($value);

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
        new TypeName($value);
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

    public function testATypeAndAFieldReserveDifferentNames(): void
    {
        // THEN
        self::assertSame(['id', 'a_v1'], [new TypeName('id')->value, new FieldName('a_v1')->value]);
        self::assertSame(['id', 'a_v1'], [new Classification('id')->value, new Classification('a_v1')->value]);
        self::assertFalse(Classification::isReserved('id'));
    }

    /** @param callable(): object $name */
    #[DataProvider('reserved')]
    public function testItRefusesAReservedName(callable $name, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new NameNotValid($message));

        // WHEN
        $name();
    }

    /** @return iterable<string, array{callable(): object, string}> */
    public static function reserved(): iterable
    {
        yield 'a type' => [static fn(): TypeName => new TypeName('a_v1'), '"a_v1" is a name reserved by the store.'];
        yield 'a field' => [static fn(): FieldName => new FieldName('id'), '"id" is a name reserved by the store.'];
    }
}
