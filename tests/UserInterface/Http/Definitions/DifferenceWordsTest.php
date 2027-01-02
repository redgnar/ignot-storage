<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Definitions;

use App\Domain\Types\Change\Difference;
use App\Domain\Types\Change\DifferenceKind;
use App\Domain\Types\Field\FieldPath;
use App\UserInterface\Http\Definitions\DifferenceWords;
use Ingot\JsonPointer;
use PHPUnit\Framework\TestCase;

final class DifferenceWordsTest extends TestCase
{
    public function testEveryKindHasItsWords(): void
    {
        // GIVEN
        $words = [];

        // WHEN
        foreach (DifferenceKind::cases() as $kind) {
            $words[$kind->name] = DifferenceWords::of(new Difference($kind, JsonPointer::fromString('/fields/0/max_length'), new FieldPath('place.city')));
        }

        // THEN
        self::assertSame([
            'Field' => 'the field "place.city" is new',
            'RequiredField' => 'the field "place.city" is new and required',
            'Removal' => 'the field "place.city" goes',
            'Kind' => '"max_length" of the field "place.city" is another',
            'Required' => 'the field "place.city" becomes required',
            'Optional' => 'the field "place.city" is not required any more',
            'WiderLimit' => '"max_length" of the field "place.city" allows more',
            'NarrowerLimit' => '"max_length" of the field "place.city" allows less',
            'Digits' => '"max_length" of the field "place.city" is another',
            'Filterable' => '"max_length" of the field "place.city" is switched',
            'Searchable' => '"max_length" of the field "place.city" is switched',
            'Target' => '"max_length" of the field "place.city" is another',
            'OnDelete' => '"max_length" of the field "place.city" is another',
            'Description' => '"max_length" of the field "place.city" is another',
            'Classification' => '"max_length" of the field "place.city" is another',
            'Order' => 'the order of "max_length" of the field "place.city" is another',
            'Option' => '"max_length" of the field "place.city" is switched',
            'Lookups' => '"max_length" of the field "place.city" is another',
            'Unique' => '"max_length" of the field "place.city" is another',
        ], $words);
        self::assertSame('"audited" is switched', DifferenceWords::of(new Difference(DifferenceKind::Option, JsonPointer::fromString('/audited'))));
    }
}
