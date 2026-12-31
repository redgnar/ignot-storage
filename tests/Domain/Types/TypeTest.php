<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\Exception\TypeNeedsMigration;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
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
        $this->expectExceptionObject(new TypeAlreadyDefined('The type "customer" already exists with a different definition.'));

        // WHEN
        $type->redefine(self::parse([self::choice(['1'])]));
    }

    public function testAChangeInPlaceIsAMinorVersion(): void
    {
        // GIVEN
        $type = self::type(['a']);
        $type->activate();
        $later = new \DateTimeImmutable('2026-12-31');
        $wider = self::parse([self::choice(['a', 'b'])]);

        // WHEN
        $type->change($wider, $later);
        $again = clone $type;
        $again->change($wider, new \DateTimeImmutable('2027-01-01'));

        // THEN
        self::assertSame($wider, $type->definition);
        self::assertSame(['1.1', $later], [$type->version->toString(), $type->versionCreatedAt]);
        self::assertSame(['1.1', $later], [$again->version->toString(), $again->versionCreatedAt]);
        self::assertTrue($again->isActive());
        self::assertSame('2026-12-29', $type->createdAt->format('Y-m-d'));
    }

    public function testOtherLookupsAloneAreNoVersion(): void
    {
        // GIVEN
        $fields = array_map(static fn(string $name): \stdClass => self::field(['name' => $name, 'kind' => 'integer', 'filterable' => true]), ['a', 'b']);
        $type = Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99'), self::parse($fields), new \DateTimeImmutable('2026-12-29'));
        $new = new TypeDefinitionParser()->parse(self::document(['fields' => $fields, 'lookups' => [['equal' => ['a', 'b']]]]));

        // WHEN
        $type->change($new, new \DateTimeImmutable('2026-12-31'));

        // THEN
        self::assertSame($new, $type->definition);
        self::assertSame('1.0', $type->version->toString());
    }

    public function testAChangeThatNeedsAMigrationChangesNothing(): void
    {
        // GIVEN
        $type = self::type(['a', 'b']);
        $before = $type->definition;

        // WHEN
        try {
            $type->change(self::parse([self::choice(['a']), self::field(['name' => 'new'])]), new \DateTimeImmutable('2026-12-31'));
            self::fail('It was accepted.');
        } catch (TypeNeedsMigration $refusal) {
        }

        // THEN
        self::assertSame(['/fields/0/options definition.needs_migration'], array_map(static fn($finding): string => $finding->pointer . ' ' . $finding->code, $refusal->findings->errors));
        self::assertSame([$before, '1.0'], [$type->definition, $type->version->toString()]);
        self::assertStringContainsString('"customer"', $refusal->getMessage());
    }

    public function testTheDefinitionOfAnotherTypeIsRefused(): void
    {
        // GIVEN
        $type = self::type(['a']);

        // WHEN
        try {
            $type->change(new TypeDefinitionParser()->parse(self::document(['name' => 'book'])), new \DateTimeImmutable('2026-12-31'));
            self::fail('It was accepted.');
        } catch (DefinitionNotValid $refusal) {
        }

        // THEN
        self::assertSame(['/name definition.other_name "customer" book'], array_map(static fn($finding): string => $finding->pointer . ' ' . $finding->code . ' ' . (preg_match('/".+?"/', $finding->message, $name) === 1 ? $name[0] : '') . ' ' . (\is_string($finding->input) ? $finding->input : ''), $refusal->findings->errors));
    }

    /** @param list<string> $options */
    private static function type(array $options): Type
    {
        return Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99'), self::parse([self::choice($options)]), new \DateTimeImmutable('2026-12-29'));
    }

    /** @param list<string> $options */
    private static function choice(array $options): \stdClass
    {
        return self::field(['kind' => 'choice', 'options' => $options]);
    }
}
