<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeDefinitionParser;
use PHPUnit\Framework\TestCase;

abstract class ObjectsTestCase extends TestCase
{
    /** One field of every kind, named after it; only the integer is required. */
    protected static function fields(): Fields
    {
        $options = [
            'text' => ['max_length' => 10],
            'integer' => ['required' => true],
            'decimal' => ['precision' => 5, 'scale' => 2],
            'date' => [],
            'datetime' => [],
            'boolean' => [],
            'choice' => ['options' => ['a', 'b']],
            'external_address' => [],
            'reference' => ['to' => 'order'],
        ];
        $fields = [];

        foreach ($options as $kind => $members) {
            $fields[] = ['name' => $kind, 'kind' => $kind, 'classification' => 'public', 'description' => 'A field.'] + $members;
        }

        return new TypeDefinitionParser()->parse(json_encode(['name' => 'order', 'description' => 'An order.', 'fields' => $fields], \JSON_THROW_ON_ERROR))->fields;
    }

    protected static function content(string $json): ObjectContent
    {
        return ObjectContentParser::parse(self::fields(), $json);
    }
}
