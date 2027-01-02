<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Register\GeneratedRegister;
use ContractRegister\Store\NewObject;
use ContractRegister\Store\ObjectType;
use PHPUnit\Framework\TestCase;

final class GeneratedRegisterTest extends TestCase
{
    public function testTheSameSeedGivesTheSameRegister(): void
    {
        // GIVEN
        $register = self::objects(120, 1);

        // WHEN
        $again = self::objects(120, 1);
        $another = self::objects(120, 2);

        // THEN
        self::assertEquals($register, $again);
        self::assertSame([], array_intersect_key($register, $another));
    }

    public function testALargerRegisterHasTheObjectsOfASmallerOne(): void
    {
        // GIVEN
        $small = self::objects(150, 1);

        // WHEN
        $large = self::objects(350, 1);

        // THEN
        self::assertEquals($small, array_intersect_key($large, $small));
    }

    public function testOneCounterpartyCanHaveManyMoreContracts(): void
    {
        // GIVEN
        $without = self::objects(20, 1);

        // WHEN
        $with = self::objects(20, 1, 1002);

        // THEN
        self::assertEquals($without, array_intersect_key($with, $without));
        $more = array_diff_key($with, $without);
        self::assertCount(1002, $more);
        self::assertSame([ObjectType::Contract->value . ' ' . array_find_key($with, static fn(NewObject $one): bool => $one->type === ObjectType::Counterparty)], array_values(array_unique(array_map(
            static fn(NewObject $one): string => $one->type->value . ' ' . (\is_string($one->content['counterparty'] ?? null) ? $one->content['counterparty'] : ''),
            $more,
        ))));
    }

    public function testALargeRegisterCanBeMadeInParts(): void
    {
        // GIVEN
        $whole = self::objects(2100, 1);

        // WHEN
        $parts = self::objects(1000, 1) + self::objects(2100, 1, from: 1000);

        // THEN
        self::assertEqualsCanonicalizing(array_keys($whole), array_keys($parts));
        self::assertEquals($whole, $parts);
    }

    public function testEveryTypeHasObjects(): void
    {
        // WHEN
        $types = array_map(static fn(NewObject $object): string => $object->type->value, self::objects(120, 1));

        // THEN
        self::assertEqualsCanonicalizing(array_column(ObjectType::cases(), 'value'), array_values(array_unique($types)));
    }

    public function testObjectsAgreeWithEachOther(): void
    {
        // GIVEN
        $objects = self::objects(1000, 1);
        $contradictions = [];

        // WHEN
        foreach ($objects as $id => $object) {
            $found = match ($object->type) {
                ObjectType::Contract => array_keys(array_filter([
                    'before the counterparty was known' => $object->content['starts_on'] < self::at($objects, $object, 'counterparty')['known_since'],
                    'before the unit was founded' => $object->content['starts_on'] < self::at($objects, $object, 'unit')['founded_on'],
                    'with a minor' => $object->content['starts_on'] < self::adultOn(self::at($objects, $object, 'counterparty')),
                    'active after its end' => $object->content['status'] === 'active' && $object->content['ends_on'] < '2026-12-01',
                    'ends before it starts' => $object->content['ends_on'] < $object->content['starts_on'],
                ])),
                ObjectType::Issue => array_keys(array_filter([
                    'settled for more than was claimed' => $object->content['amount_settled'] > $object->content['amount_claimed'],
                    'before the contract' => $object->content['happened_on'] < self::at($objects, $object, 'contract')['starts_on'],
                    'after the contract' => $object->content['happened_on'] > self::at($objects, $object, 'contract')['ends_on'],
                ])),
                ObjectType::Counterparty => array_keys(array_filter([
                    'known as a minor' => $object->content['known_since'] < self::adultOn($object->content),
                    'a person as a subsidiary' => self::hasPersonAsSubsidiary($objects, $object),
                ])),
                default => [],
            };

            foreach ($found as $contradiction) {
                $contradictions[$contradiction] = $id;
            }
        }

        // THEN
        self::assertSame([], $contradictions);
    }

    /**
     * @param array<string, NewObject> $objects
     *
     * @return array<string, mixed> the content of what the field points at
     */
    private static function at(array $objects, NewObject $object, string $field): array
    {
        $id = $object->content[$field];
        self::assertIsString($id);

        return $objects[$id]->content;
    }

    /** @param array<string, mixed> $counterparty */
    private static function adultOn(array $counterparty): string
    {
        $born = $counterparty['born_on'] ?? null;

        return \is_string($born) ? new \DateTimeImmutable($born)->modify('+18 years')->format('Y-m-d') : '';
    }

    /** @param array<string, NewObject> $objects */
    private static function hasPersonAsSubsidiary(array $objects, NewObject $object): bool
    {
        /** @var list<array{other: string, kind: string}> $relations */
        $relations = $object->content['relations'] ?? [];

        return array_any($relations, static fn(array $one): bool => $one['kind'] === 'subsidiary' && $objects[$one['other']]->content['kind'] === 'person');
    }

    /** @return array<string, NewObject> */
    private static function objects(int $counterparties, int $seed, int $largest = 0, int $from = 0): array
    {
        $objects = [];

        foreach (new GeneratedRegister($counterparties, $seed, $largest, $from)->batches() as $batch) {
            foreach ($batch as $object) {
                self::assertArrayNotHasKey($object->id->value, $objects);
                $objects[$object->id->value] = $object;
            }
        }

        return $objects;
    }
}
