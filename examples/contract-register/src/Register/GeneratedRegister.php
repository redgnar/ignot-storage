<?php

declare(strict_types=1);

namespace ContractRegister\Register;

use ContractRegister\Store\Batch;
use ContractRegister\Store\NewObject;
use ContractRegister\Store\ObjectId;
use ContractRegister\Store\ObjectType;

/** The same register for the same seed. One with more counterparties has all of those of a smaller one. */
final readonly class GeneratedRegister
{
    private const int DEPARTMENTS = 5;
    private const int TEAMS_OF_A_DEPARTMENT = 4;
    private const int UNITS = 1 + self::DEPARTMENTS + self::DEPARTMENTS * self::TEAMS_OF_A_DEPARTMENT;
    private const int EMPLOYEES_OF_A_UNIT = 3;
    private const int COUNTERPARTIES_IN_A_BATCH = 100;
    private const int COUNTERPARTIES_IN_A_LATER_BATCH = 1000;
    /** Behind the contracts of all others. */
    private const int FIRST_OF_THE_LARGEST = 1_000_000_000;
    /** More than anybody has addresses or contracts, so that their numbers do not meet. */
    private const int PARTS = 10;

    private const array CITIES = [
        ['Lublin', '20-001'], ['Kraków', '30-001'], ['Gdańsk', '80-001'], ['Poznań', '60-001'], ['Łódź', '90-001'],
        ['Wrocław', '50-001'], ['Rzeszów', '35-001'], ['Toruń', '87-100'],
    ];
    private const array STREETS = ['Lipowa', 'Polna', 'Leśna', 'Ogrodowa', 'Krótka', 'Słoneczna', 'Łąkowa'];
    private const array FIRST_NAMES = ['Anna', 'Jan', 'Maria', 'Piotr', 'Ewa', 'Tomasz', 'Zofia', 'Łukasz', 'Julia', 'Adam'];
    private const array LAST_NAMES = [
        'Nowak', 'Kowalczyk', 'Mazur', 'Zając', 'Król', 'Wróbel', 'Sikora', 'Żak', 'Baran', 'Duda', 'Pawlak', 'Śliwa', 'Kubiak', 'Wilk',
    ];
    private const array BUSINESSES = ['Bakery', 'Garage', 'Carpentry', 'Bookshop', 'Transport', 'Print shop'];
    private const array GOODS = ['Paper', 'Furniture', 'Tools', 'Cables', 'Paint', 'Timber'];

    /** Name, category above, months of notice, renews. */
    private const array CATEGORIES = [
        ['Property', null, 3, true],
        ['Supplies', null, 1, true],
        ['Services', null, 1, false],
        ['Office lease', 0, 3, true],
        ['Warehouse lease', 0, 3, true],
        ['Materials', 1, 1, true],
        ['Equipment', 1, 1, false],
        ['Cleaning', 2, 3, true],
        ['Training', 2, 0, false],
    ];
    private const int FIRST_NARROW_CATEGORY = 3;
    private const array LEASES = [3, 4];
    private const array SUPPLIES = [5, 6];

    public function __construct(
        private int $counterparties,
        private int $seed,
        private int $contractsOfTheLargest = 0,
        private int $from = 0,
    ) {
        if ($from % self::COUNTERPARTIES_IN_A_LATER_BATCH !== 0) {
            throw new \InvalidArgumentException(\sprintf('It can go on behind a multiple of %d counterparties.', self::COUNTERPARTIES_IN_A_LATER_BATCH));
        }

        if ($counterparties < 1) {
            throw new \InvalidArgumentException('A register has at least one counterparty.');
        }
    }

    /** @return iterable<Batch> each points only at objects of those before it */
    public function batches(): iterable
    {
        yield $this->batch($this->unit(...), 0, 1);
        yield $this->batch($this->unit(...), 1, self::DEPARTMENTS);
        yield $this->batch($this->unit(...), 1 + self::DEPARTMENTS, self::UNITS - 1 - self::DEPARTMENTS);
        yield $this->batch($this->employee(...), 0, self::UNITS * self::EMPLOYEES_OF_A_UNIT);
        yield $this->batch($this->category(...), 0, self::FIRST_NARROW_CATEGORY);
        yield $this->batch($this->category(...), self::FIRST_NARROW_CATEGORY, \count(self::CATEGORIES) - self::FIRST_NARROW_CATEGORY);

        for ($first = $this->from; $first < $this->counterparties; $first += $size) {
            $size = $first < self::COUNTERPARTIES_IN_A_LATER_BATCH ? self::COUNTERPARTIES_IN_A_BATCH : self::COUNTERPARTIES_IN_A_LATER_BATCH;

            yield from $this->counterpartiesFrom($first, min($size, $this->counterparties - $first));
        }

        for ($first = 0; $first < $this->contractsOfTheLargest; $first += self::COUNTERPARTIES_IN_A_LATER_BATCH) {
            yield $this->batch($this->contractOfTheLargest(...), $first, min(self::COUNTERPARTIES_IN_A_LATER_BATCH, $this->contractsOfTheLargest - $first));
        }
    }

    /** @param callable(int): NewObject $object */
    private function batch(callable $object, int $first, int $count): Batch
    {
        return new Batch(...array_map($object, range($first, $first + $count - 1)));
    }

    /** @return iterable<Batch> */
    private function counterpartiesFrom(int $first, int $count): iterable
    {
        $counterparties = $addresses = $contracts = $terms = $issues = [];

        for ($number = $first; $number < $first + $count; ++$number) {
            $dice = $this->dice(ObjectType::Counterparty, $number);
            $knownSince = self::knownSince($dice);
            $counterparties[] = $counterparty = $this->counterparty($number, $first, $knownSince, $dice);

            for ($part = 0, $parts = $dice->between(1, 3); $part < $parts; ++$part) {
                $addresses[] = $this->address($number * self::PARTS + $part, $counterparty, $part === 0);
            }

            for ($part = 0, $parts = $dice->between(0, 5); $part < $parts; ++$part) {
                $contract = $number * self::PARTS + $part;
                $category = $dice->between(self::FIRST_NARROW_CATEGORY, \count(self::CATEGORIES) - 1);
                $contracts[] = $written = $this->contract($contract, $counterparty, $knownSince, $category);

                if (\in_array($category, self::SUPPLIES, true)) {
                    $terms[] = $this->supplyTerms($contract);
                } elseif (\in_array($category, self::LEASES, true)) {
                    $terms[] = $this->leaseTerms($contract, $category);
                }

                if ($dice->chance(15) && $written->content['status'] !== 'draft') {
                    $issues[] = $this->issue($contract, $number, $written->content['status'] === 'active');
                }
            }
        }

        foreach ([$counterparties, $addresses, $contracts, $terms, $issues] as $objects) {
            if ($objects !== []) {
                yield new Batch(...$objects);
            }
        }
    }

    /** Contracts begin at least 400 days ago, and go on for 12 years. */
    private static function knownSince(Dice $dice): \DateTimeImmutable
    {
        return $dice->daysAgo(400, 4000);
    }

    private function unit(int $number): NewObject
    {
        $dice = $this->dice(ObjectType::Unit, $number);
        $parent = match (true) {
            $number === 0 => null,
            $number <= self::DEPARTMENTS => 0,
            default => 1 + intdiv($number - 1 - self::DEPARTMENTS, self::TEAMS_OF_A_DEPARTMENT),
        };

        return $this->object(ObjectType::Unit, $number, [
            'name' => match (true) {
                $number === 0 => 'The organisation',
                $number <= self::DEPARTMENTS => 'Department ' . $number,
                default => 'Team ' . $number,
            },
            'status' => $number > self::DEPARTMENTS && $dice->chance(15) ? 'paused' : 'active',
            'parent' => $parent === null ? null : $this->id(ObjectType::Unit, $parent),
            'founded_on' => $dice->daysAgo(4000, 9000)->format('Y-m-d'),
            'address' => self::addressOf($dice),
        ]);
    }

    private function employee(int $number): NewObject
    {
        $dice = $this->dice(ObjectType::Employee, $number);

        return $this->object(ObjectType::Employee, $number, [
            'last_name' => $dice->pick(self::LAST_NAMES),
            'first_name' => $dice->pick(self::FIRST_NAMES),
            'email' => \sprintf('employee%d@example.com', $number),
            'role' => $number % self::EMPLOYEES_OF_A_UNIT === 0 ? 'manager' : $dice->pick(['specialist', 'assistant', 'lawyer']),
            'active' => true,
            'unit' => $this->id(ObjectType::Unit, intdiv($number, self::EMPLOYEES_OF_A_UNIT)),
            'phones' => self::phonesOf($dice),
        ]);
    }

    private function category(int $number): NewObject
    {
        [$name, $parent, $notice, $renews] = self::CATEGORIES[$number];

        return $this->object(ObjectType::ContractCategory, $number, [
            'name' => $name,
            'parent' => $parent === null ? null : $this->id(ObjectType::ContractCategory, $parent),
            'notice_months' => $notice,
            'renews' => $renews,
        ]);
    }

    private function counterparty(int $number, int $firstOfTheBatch, \DateTimeImmutable $knownSince, Dice $dice): NewObject
    {
        $unit = $dice->between(1, self::UNITS - 1);
        $company = $this->isCompany($number);
        $content = [
            'kind' => $company ? 'company' : 'person',
            'name' => $company
                ? \sprintf('%s %s %d', $dice->pick(self::BUSINESSES), $dice->pick(self::LAST_NAMES), $number)
                : $dice->pick(self::LAST_NAMES),
            'email' => \sprintf('counterparty%d@example.com', $number),
            'phones' => self::phonesOf($dice),
            'unit' => $this->id(ObjectType::Unit, $unit),
            'contact' => $this->id(ObjectType::Employee, $unit * self::EMPLOYEES_OF_A_UNIT + $dice->between(0, self::EMPLOYEES_OF_A_UNIT - 1)),
            'known_since' => $knownSince->format('Y-m-d'),
            'tags' => $dice->some(['key partner', 'newsletter', 'by phone only', 'local']),
        ];
        $content += $company
            ? ['tax_number' => '000' . $dice->digits(7)]
            : ['first_name' => $dice->pick(self::FIRST_NAMES), 'born_on' => $dice->daysAgo(11_000, 30_000)->format('Y-m-d')];

        // Another counterparty of the same batch may not have been written yet.
        if ($firstOfTheBatch > 0 && $dice->chance(25)) {
            $other = $dice->between(0, $firstOfTheBatch - 1);
            $content['relations'] = [[
                'other' => $this->id(ObjectType::Counterparty, $other),
                'kind' => match (true) {
                    !$company => 'guarantor',
                    $this->isCompany($other) => $dice->pick(['owner', 'subsidiary', 'subcontractor']),
                    default => 'owner',
                },
                'since' => $dice->daysAgo(30, 2000)->format('Y-m-d'),
            ]];
        }

        return $this->object(ObjectType::Counterparty, $number, $content);
    }

    private function isCompany(int $counterparty): bool
    {
        return new Dice($this->name(ObjectType::Counterparty, $counterparty) . '/kind')->chance(70);
    }

    private function address(int $number, NewObject $counterparty, bool $main): NewObject
    {
        $dice = $this->dice(ObjectType::CounterpartyAddress, $number);
        $person = $counterparty->content['kind'] === 'person';

        return $this->object(ObjectType::CounterpartyAddress, $number, [
            'counterparty' => $counterparty->id->value,
            'kind' => match (true) {
                $main => $person ? 'home' : 'seat',
                default => $person ? 'correspondence' : $dice->pick(['branch', 'correspondence']),
            },
            ...self::addressOf($dice),
        ]);
    }

    private function contract(int $number, NewObject $counterparty, \DateTimeImmutable $knownSince, int $category): NewObject
    {
        $dice = $this->dice(ObjectType::Contract, $number);
        $status = $dice->pick(['draft', 'active', 'active', 'active', 'active', 'terminated', 'ended']);
        $start = $status === 'draft' ? $dice->daysAgo(-60, 0) : $dice->dayFrom($knownSince, 400);

        return $this->object(ObjectType::Contract, $number, [
            'number' => $status === 'draft' ? null : \sprintf('%s/%d', $start->format('Y'), $number),
            'counterparty' => $counterparty->id->value,
            'unit' => $counterparty->content['unit'],
            'category' => $this->id(ObjectType::ContractCategory, $category),
            'status' => $status,
            'starts_on' => $start->format('Y-m-d'),
            'ends_on' => ($status === 'ended' ? $dice->daysAgo(1, 300) : $start->modify('+12 years'))->format('Y-m-d'),
            'subject' => self::CATEGORIES[$category][0] . ' for the unit',
            'yearly_value' => $dice->between(40_000, 25_000_000) / 100,
            'payment' => [
                'frequency' => $dice->pick(['yearly', 'half_yearly', 'quarterly', 'monthly']),
                'method' => $dice->pick(['direct_debit', 'transfer']),
            ],
            'termination' => $status !== 'terminated' ? null : [
                'reason' => $dice->pick(['by_us', 'by_counterparty', 'not_performed', 'not_paid', 'replaced']),
                'on' => $dice->daysAgo(1, 300)->format('Y-m-d'),
            ],
        ]);
    }

    /** More contracts for the first counterparty, who has as many as anybody otherwise. */
    private function contractOfTheLargest(int $number): NewObject
    {
        $dice = $this->dice(ObjectType::Counterparty, 0);
        $knownSince = self::knownSince($dice);

        return $this->contract(
            self::FIRST_OF_THE_LARGEST + $number,
            $this->counterparty(0, 0, $knownSince, $dice),
            $knownSince,
            self::FIRST_NARROW_CATEGORY + $number % (\count(self::CATEGORIES) - self::FIRST_NARROW_CATEGORY),
        );
    }

    private function leaseTerms(int $contract, int $category): NewObject
    {
        $dice = $this->dice(ObjectType::LeaseTerms, $contract);

        return $this->object(ObjectType::LeaseTerms, $contract, [
            'contract' => $this->id(ObjectType::Contract, $contract),
            'premises' => self::CATEGORIES[$category][0] === 'Office lease' ? 'office' : 'warehouse',
            'area' => $dice->between(250, 30_000) / 10,
            'deposit' => $dice->between(1, 90) * 1000,
            'includes' => $dice->some(['heating', 'water', 'electricity', 'parking']),
        ]);
    }

    private function supplyTerms(int $contract): NewObject
    {
        $dice = $this->dice(ObjectType::SupplyTerms, $contract);

        return $this->object(ObjectType::SupplyTerms, $contract, [
            'contract' => $this->id(ObjectType::Contract, $contract),
            'goods' => $dice->pick(self::GOODS),
            'delivery_days' => $dice->between(1, 60),
            'least_order' => $dice->between(1, 50) * 10,
            'warranty_months' => $dice->pick([0, 12, 24, 36]),
            'delivery' => $dice->pick(['by_supplier', 'by_us', 'by_carrier']),
        ]);
    }

    private function issue(int $contract, int $counterparty, bool $contractGoesOn): NewObject
    {
        $dice = $this->dice(ObjectType::Issue, $contract);
        $status = $dice->pick(['open', 'settled', 'settled', 'rejected']);
        // Contracts begin at least 400 days ago, and end or are terminated in the last 300.
        $happened = $dice->daysAgo($contractGoesOn ? 20 : 310, 390);
        $reported = $happened->modify(\sprintf('+%d hours', $dice->between(8, 200)));
        $events = [['at' => $reported->format(\DATE_RFC3339), 'kind' => 'reported', 'note' => 'By phone.']];

        if ($status !== 'open') {
            $events[] = [
                'at' => $reported->modify('+10 days')->format(\DATE_RFC3339),
                'kind' => $status === 'settled' ? 'settlement' : 'closed',
            ];
        }

        $claimed = $dice->between(100, 20_000);

        return $this->object(ObjectType::Issue, $contract, [
            'number' => \sprintf('I-%d-%d', $counterparty, $contract),
            'contract' => $this->id(ObjectType::Contract, $contract),
            'handler' => $this->id(ObjectType::Employee, $dice->between(0, self::UNITS * self::EMPLOYEES_OF_A_UNIT - 1)),
            'status' => $status,
            'happened_on' => $happened->format('Y-m-d'),
            'reported_at' => $reported->format(\DATE_RFC3339),
            'description' => 'A generated issue.',
            'amount_claimed' => $claimed,
            'amount_settled' => $status === 'settled' ? $dice->between(5000, $claimed * 100) / 100 : null,
            'events' => $events,
        ]);
    }

    /** @return array{street: string, postal_code: string, city: string} */
    private static function addressOf(Dice $dice): array
    {
        [$city, $code] = $dice->pick(self::CITIES);

        return ['street' => $dice->pick(self::STREETS) . ' ' . $dice->between(1, 120), 'postal_code' => $code, 'city' => $city];
    }

    /** @return list<array{number: string}> */
    private static function phonesOf(Dice $dice): array
    {
        return array_map(static fn(): array => ['number' => '+48 000 ' . $dice->digits(6)], range(1, $dice->between(1, 2)));
    }

    /** @param array<string, mixed> $content */
    private function object(ObjectType $type, int $number, array $content): NewObject
    {
        return new NewObject($type, new ObjectId($this->id($type, $number)), $content);
    }

    private function dice(ObjectType $type, int $number): Dice
    {
        return new Dice($this->name($type, $number));
    }

    private function id(ObjectType $type, int $number): string
    {
        $random = hash('sha256', 'id/' . $this->name($type, $number));

        // A minute between two objects, from the first day of 2020.
        return \sprintf(
            '%s-7%s-8%s-%s',
            substr_replace(\sprintf('%012x', (1_577_836_800 + $number * 60) * 1000), '-', 8, 0),
            substr($random, 0, 3),
            substr($random, 3, 3),
            substr($random, 6, 12),
        );
    }

    private function name(ObjectType $type, int $number): string
    {
        return \sprintf('%d/%s/%d', $this->seed, $type->value, $number);
    }
}
