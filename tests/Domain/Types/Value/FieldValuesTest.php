<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Value;

use App\Domain\Objects\ObjectContentParser;
use App\Tests\Domain\Types\DefinitionTestCase;

final class FieldValuesTest extends DefinitionTestCase
{
    public function testEveryValueCounts(): void
    {
        // GIVEN
        $fields = self::parse([
            self::field(['name' => 'note']),
            self::field(['name' => 'delivery', 'kind' => 'structure', 'fields' => [self::field(['name' => 'city']), self::field(['name' => 'street'])]]),
            self::field(['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text']]),
        ])->fields;

        // WHEN
        $content = ObjectContentParser::parse($fields, '{"note":"x","delivery":{"city":"a","street":"b"},"tags":["a","b","c"]}');

        // THEN
        self::assertSame(8, $content->values->size());
    }
}
