<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\TypeId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValuesTest extends TestCase
{
    /** @param class-string<Description|ChoiceOption|TypeId> $class */
    #[DataProvider('accepted')]
    public function testItKeepsAValidValue(string $class, string $value): void
    {
        // WHEN
        $object = new $class($value);

        // THEN
        self::assertSame($value, $object->value);
    }

    /** @return iterable<string, array{class-string<Description|ChoiceOption|TypeId>, string}> */
    public static function accepted(): iterable
    {
        yield 'the longest description' => [Description::class, str_repeat('ż', 1000)];
        yield 'a description of two lines' => [Description::class, "a\nb\n"];
        yield 'the longest option' => [ChoiceOption::class, str_repeat('ż', 64)];
        yield 'an id' => [TypeId::class, '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99'];
    }

    /** @param class-string<Description|ChoiceOption|TypeId> $class */
    #[DataProvider('refused')]
    public function testItRefusesAValueThatIsNotOne(string $class, string $value, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        new $class($value);
    }

    /** @return iterable<string, array{class-string<Description|ChoiceOption|TypeId>, string, string}> */
    public static function refused(): iterable
    {
        $description = 'A description says something, in at most 1000 characters.';
        yield 'an empty description' => [Description::class, '', $description];
        yield 'a description of spaces' => [Description::class, " \n", $description];
        yield 'a description with a NUL' => [Description::class, "a\0", $description];
        yield 'a description that is not UTF-8' => [Description::class, "a\xFF", $description];
        yield 'a description too long' => [Description::class, str_repeat('ż', 1001), $description];
        $option = 'An option has 1 to 64 characters and no control characters.';
        yield 'an empty option' => [ChoiceOption::class, '', $option];
        yield 'an option too long' => [ChoiceOption::class, str_repeat('ż', 65), $option];
        yield 'an option with a new line' => [ChoiceOption::class, "a\n", $option];

        foreach (['A0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99', '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99a', '0195C1A2-7b3e-7f10-9c44-2a6d5e8f0b99', "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99\n"] as $id) {
            yield 'an id ' . $id => [TypeId::class, $id, \sprintf('"%s" is not a UUID in lowercase.', $id)];
        }
    }
}
