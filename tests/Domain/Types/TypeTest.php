<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\Type;
use App\Domain\Types\TypeState;

final class TypeTest extends DefinitionTestCase
{
    public function testANewTypeIsNotActiveYet(): void
    {
        // WHEN
        $type = self::type(['01']);

        // THEN
        self::assertSame(TypeState::Creating, $type->state);
        self::assertFalse($type->isActive());
        self::assertSame('1.0', $type->version->toString());
    }

    public function testATypeThatIsNotActiveTakesAnotherDefinition(): void
    {
        // GIVEN
        $type = self::type(['01']);
        $other = self::parse([self::choice(['1'])]);

        // WHEN
        $type->redefine($other);

        // THEN
        self::assertSame($other, $type->definition);
        self::assertFalse($type->isActive());
    }

    public function testAnActiveTypeTakesTheSameDefinition(): void
    {
        // GIVEN
        $type = self::type(['01']);
        $type->activate();

        // WHEN
        $type->redefine(self::parse([self::choice(['01'])]));

        // THEN
        self::assertTrue($type->isActive());
    }

    public function testAnActiveTypeRefusesADifferentDefinition(): void
    {
        // GIVEN
        $type = self::type(['01']);
        $type->activate();

        // THEN
        $this->expectExceptionObject(TypeAlreadyDefined::named('customer'));

        // WHEN
        $type->redefine(self::parse([self::choice(['1'])]));
    }

    /** @param list<string> $options */
    private static function type(array $options): Type
    {
        return Type::define('an-id', self::parse([self::choice($options)]), new \DateTimeImmutable('2026-12-29'));
    }

    /** @param list<string> $options */
    private static function choice(array $options): \stdClass
    {
        return self::field(['kind' => 'choice', 'options' => $options]);
    }
}
