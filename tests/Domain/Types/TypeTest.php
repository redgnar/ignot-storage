<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Migrations\MigrationId;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\ComparedFields;
use App\Domain\Types\Description;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Exception\TypeNeedsMigration;
use App\Domain\Types\Exception\UnexpectedVersion;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\Field\Classification;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Lookup;
use App\Domain\Types\Lookups;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeState;
use App\Domain\Types\TypeVersion;
use App\Domain\Types\UniqueFields;
use App\Domain\Types\Value\SimpleValue;
use Ingot\Tree\JsonNode;
use PHPUnit\Framework\Attributes\TestWith;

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

    /** Otherwise the stored definition would be another one under the same version. */
    public function testADifferenceThatNobodyComparesIsNotStored(): void
    {
        // GIVEN
        $with = static fn(string $setting): TypeDefinition => new TypeDefinition(new TypeName('customer'), new Description('A.'), new Fields(new class (new FieldName('a'), $setting) extends SimpleField {
            public function __construct(FieldName $name, public readonly string $setting)
            {
                parent::__construct($name, new Classification('public'), new Description('A.'));
            }

            public function read(JsonNode $json): SimpleValue
            {
                throw new \LogicException('It has no values.');
            }
        }));
        $type = Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99'), $with('one'), new \DateTimeImmutable('2026-12-29'));
        $type->change($with('one'), new \DateTimeImmutable('2026-12-31'));

        // THEN
        $this->expectException(\LogicException::class);

        // WHEN
        $type->change($with('two'), new \DateTimeImmutable('2026-12-31'));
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

    public function testAMigrationKeepsEverybodyElseFromChangingTheType(): void
    {
        // GIVEN
        $type = self::type(['a']);
        $migration = new MigrationId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b77');
        $type->refuseWhileMigrating();
        $before = $type->definition;

        // WHEN
        $type->beginMigration($migration);

        // THEN
        foreach ([
            static fn() => $type->refuseWhileMigrating(),
            static fn() => $type->beginMigration(new MigrationId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b78')),
            static fn() => $type->change($before, new \DateTimeImmutable()),
            static fn() => $type->useLookups($before->lookups),
        ] as $change) {
            try {
                $change();
                self::fail('It was accepted.');
            } catch (TypeIsMigrating $refusal) {
                self::assertSame('The type "customer" is being migrated. Its objects can be read, and be written again after the migration 0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b77.', $refusal->getMessage());
            }
        }

        self::assertSame($migration, $type->migration);

        // WHEN
        $type->abandonMigration();

        // THEN
        self::assertNull($type->migration);
        self::assertSame([$before, '1.0'], [$type->definition, $type->version->toString()]);
        $type->refuseWhileMigrating();
    }

    public function testAMigrationThatEndsMakesAMajorVersion(): void
    {
        // GIVEN
        $type = self::type(['a']);
        $type->change(self::parse([self::choice(['a', 'b'])]), new \DateTimeImmutable('2026-12-30'));
        $type->beginMigration(new MigrationId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b77'));
        $later = new \DateTimeImmutable('2026-12-31');
        $new = self::parse([self::field(['name' => 'scan', 'kind' => 'file'])]);
        $became = new FieldSuccession(['status' => null]);

        // THEN
        self::assertFalse($type->keepsFiles());

        // WHEN
        $type->migrateTo($new, $became, $later);

        // THEN
        self::assertSame([$new, '2.0', $later, null], [$type->definition, $type->version->toString(), $type->versionCreatedAt, $type->migration]);
        self::assertSame([true, false, $became], [$type->keepsFiles(), $type->hadFiles, $type->became]);

        // WHEN
        $type->change(self::parse([self::field(['name' => 'scan', 'kind' => 'file']), self::field(['name' => 'note', 'kind' => 'text'])]), $later);

        // THEN
        self::assertSame(['2.1', 0], [$type->version->toString(), iterator_count($type->became->getIterator())]);

        // WHEN
        $type->migrateTo(self::parse([self::choice(['a'])]), new FieldSuccession(), $later);

        // THEN
        self::assertSame(['3.0', true, true], [$type->version->toString(), $type->keepsFiles(), $type->hadFiles]);
    }

    public function testItKnowsSinceWhenEachFieldIsTheOneAtItsPlace(): void
    {
        // GIVEN
        $fields = static fn(string ...$names): TypeDefinition => self::parse(array_map(static fn(string $name): \stdClass => self::field(['name' => $name, 'kind' => 'text']), array_values($names)));
        $now = new \DateTimeImmutable('2026-12-31');
        $type = Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), $fields('a', 'b', 'c'), $now);
        $type->activate();

        // WHEN
        $type->change($fields('a', 'b', 'c', 'd'), $now);

        // THEN
        self::assertSame([], self::beginnings($type));

        // WHEN
        $new = $fields('a', 'b', 'd', 'e');
        $became = new FieldSuccession(['a' => new FieldPath('b'), 'b' => new FieldPath('a'), 'c' => null]);
        $after = $type->beginningsAfter($new, $became);
        $type->migrateTo($new, $became, $now);

        // THEN
        self::assertSame(['a' => 2, 'b' => 2, 'e' => 2], self::beginnings($type));
        self::assertEquals($after, $type->beginnings);

        // WHEN
        $type->change($fields('a', 'b', 'd', 'e', 'c'), $now);
        $type->migrateTo($fields('a', 'c', 'd', 'b'), new FieldSuccession(['b' => null, 'e' => null]), $now);

        // THEN
        self::assertSame(['a' => 2, 'c' => 2, 'b' => 3], self::beginnings($type));
        self::assertSame(1, $type->beginnings->of(new FieldPath('d'))->value);
    }

    /** @return array<string, int> */
    private static function beginnings(Type $type): array
    {
        return array_map(static fn(MajorVersion $major): int => $major->value, iterator_to_array($type->beginnings));
    }

    public function testWhatSomebodySeesOfItHasTheLookupsTheyCanUseAndNamesNoFieldTheyCannotCompare(): void
    {
        // GIVEN
        $members = ['kind' => 'integer', 'filterable' => true];
        $definition = new TypeDefinitionParser()->parse(self::document([
            'versioned' => true,
            'audited' => true,
            'erasable' => true,
            'fields' => array_map(static fn(string $name): \stdClass => self::field(['name' => $name] + $members), ['a', 'b', 'c', 'd']),
            'lookups' => [['equal' => ['a', 'b']], ['equal' => ['a'], 'sort' => 'c'], ['equal' => ['b'], 'sort' => 'a'], ['equal' => ['b', 'd']]],
            'unique' => [['a', 'b'], ['a', 'c'], ['d'], ['b']],
        ]));
        $type = Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99'), $definition, new \DateTimeImmutable('2026-12-29'));
        $type->activate();
        [$a, $b, $c] = iterator_to_array($definition->fields);
        self::assertInstanceOf(SimpleField::class, $c);

        // WHEN
        $seen = $type->showing(new Fields($a, $b, new MaskedField($c)));

        // THEN
        self::assertSame(['["a","b"]', '["b","a"]'], array_map(static fn(Lookup $lookup): string => json_encode(array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($lookup->fields(), false)), \JSON_THROW_ON_ERROR), iterator_to_array($seen->definition->lookups)));
        self::assertSame([['a', 'b'], ['b']], array_map(static fn(UniqueFields $rule): array => array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($rule)), iterator_to_array($seen->definition->unique)));
        self::assertSame([$type->id, $type->version, $type->state, $type->createdAt], [$seen->id, $seen->version, $seen->state, $seen->createdAt]);
        self::assertSame([3, true, true, true, $definition->name, $definition->description], [\count($seen->definition->fields), $seen->definition->versioned, $seen->definition->audited, $seen->definition->erasable, $seen->definition->name, $seen->definition->description]);
        self::assertCount(4, $type->definition->fields);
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

    #[TestWith(['1.0'])]
    #[TestWith(['2.1'])]
    public function testAChangeMadeForAnotherVersionIsRefused(string $expected): void
    {
        // GIVEN
        $type = self::type(['a']);
        $type->activate();
        $type->change($now = self::parse([self::choice(['a', 'b'])]), new \DateTimeImmutable());
        $expected = ExpectedVersion::parse($expected);
        $lookups = new Lookups(new Lookup(new ComparedFields(new FieldName('a')), new FieldName('b')));

        // WHEN
        $type->change($now, new \DateTimeImmutable(), $expected);
        $type->useLookups($now->lookups, $expected);
        $refused = [];

        foreach ([static fn() => $type->change(self::parse([self::choice(['a', 'b', 'c'])]), new \DateTimeImmutable(), $expected), static fn() => $type->useLookups($lookups, $expected)] as $change) {
            try {
                $change();
            } catch (UnexpectedVersion $refusal) {
                $refused[] = $refusal->getMessage();
            }
        }

        // THEN
        self::assertSame(array_fill(0, 2, \sprintf('Version %s was expected, and the type is at version 1.1.', $expected->value->toString())), $refused);
        self::assertSame([true, '1.1'], [$now->equals($type->definition), $type->version->toString()]);
    }

    public function testAChangeMadeForThisVersionIsMade(): void
    {
        // GIVEN
        $type = self::type(['a']);

        // WHEN
        $type->change(self::parse([self::choice(['a', 'b'])]), new \DateTimeImmutable(), ExpectedVersion::parse('1.0'));
        $type->useLookups($type->definition->lookups, ExpectedVersion::parse('1.1'));

        // THEN
        self::assertSame('1.1', $type->version->toString());
    }

    #[TestWith(['1.0'])]
    #[TestWith(['999999999.999999999'])]
    #[TestWith(['10.20'])]
    public function testAVersionIsReadAsItIsWritten(string $text): void
    {
        self::assertSame($text, TypeVersion::parse($text)->toString());
    }

    #[TestWith([''])]
    #[TestWith(['1'])]
    #[TestWith(['0.1'])]
    #[TestWith(['01.0'])]
    #[TestWith(['1.01'])]
    #[TestWith(['1.0.0'])]
    #[TestWith(['v1.0'])]
    #[TestWith(["1.0\n"])]
    #[TestWith(['1000000000.0'])]
    #[TestWith(['1.1000000000'])]
    public function testWhatIsNoVersionIsRefused(string $text): void
    {
        $this->expectException(ValueNotValid::class);
        $this->expectExceptionMessage('A version is written like 2.1.');
        TypeVersion::parse($text);
    }
}
