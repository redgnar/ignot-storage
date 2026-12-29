<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use PHPUnit\Framework\TestCase;

abstract class DefinitionTestCase extends TestCase
{
    /** @param array<string, mixed> $members */
    protected static function field(array $members): \stdClass
    {
        return (object) ($members + ['name' => 'status', 'kind' => 'text', 'classification' => 'public', 'description' => 'A field.']);
    }

    /** @param list<mixed> $fields */
    protected static function parse(array $fields): TypeDefinition
    {
        return new TypeDefinitionParser()->parse(self::document(['fields' => $fields]));
    }

    /**
     * @template T
     *
     * @param iterable<T> $elements
     *
     * @return T
     */
    protected static function firstOf(iterable $elements): mixed
    {
        foreach ($elements as $element) {
            return $element;
        }

        self::fail('There is nothing in it.');
    }

    /** @param array<string, mixed> $members */
    protected static function document(array $members): string
    {
        return json_encode($members + ['name' => 'customer', 'description' => 'A customer.', 'fields' => [self::field([])]], \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $expected each a pointer and a code
     */
    protected static function assertRefused(array $expected, string $json): DefinitionNotValid
    {
        try {
            new TypeDefinitionParser()->parse($json);
        } catch (DefinitionNotValid $refusal) {
            $findings = [];

            foreach ($refusal->findings as $finding) {
                $findings[] = $finding->pointer . ' ' . $finding->code;
            }

            self::assertEqualsCanonicalizing($expected, $findings);

            return $refusal;
        }

        self::fail('The definition was accepted.');
    }
}
