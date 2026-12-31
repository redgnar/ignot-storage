<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;
use PHPUnit\Framework\TestCase;

final class TypeNamesTest extends TestCase
{
    public function testEachNameIsThereOnceAndInOneOrder(): void
    {
        // GIVEN
        $names = new TypeNames(new TypeName('unit'), new TypeName('book'), new TypeName('unit'), new TypeName('a10'), new TypeName('a9'));

        // THEN
        self::assertSame(['a10', 'a9', 'book', 'unit'], array_map(static fn(TypeName $name): string => $name->value, iterator_to_array($names)));
    }
}
