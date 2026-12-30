<?php

declare(strict_types=1);

namespace Brokerage\Office;

use Brokerage\Store\Batch;
use Brokerage\Store\NewObject;
use Brokerage\Store\ObjectId;
use Brokerage\Store\ObjectType;

/** The same office for the same seed. One with more customers has all of those of a smaller one. */
final readonly class GeneratedOffice
{
    private const int REGIONS = 5;
    private const int BROKERS_OF_A_REGION = 4;
    private const int BROKERS = 1 + self::REGIONS + self::REGIONS * self::BROKERS_OF_A_REGION;
    private const int EMPLOYEES_OF_A_BROKER = 3;
    private const int CUSTOMERS_IN_A_BATCH = 100;
    /** The highest number of addresses, contracts and claims, so that their ids do not meet. */
    private const int PARTS = 10;

    private const array INSURERS = ['Amber', 'Birch', 'Cedar', 'Delta', 'Ember', 'Falcon', 'Granite', 'Harbour'];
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
    private const array CARS = [['Astra Nova', 'One'], ['Borealis', 'Lynx'], ['Corvid', 'Estate'], ['Dunlin', 'City']];

    /** Name, line above, months of notice, renews. */
    private const array LINES = [
        ['Property', null, 3, true],
        ['Vehicles', null, 1, true],
        ['People', null, 1, false],
        ['Home', 0, 3, true],
        ['Household contents', 0, 3, true],
        ['Car', 1, 1, true],
        ['Motorcycle', 1, 1, true],
        ['Accident', 2, 3, true],
        ['Travel', 2, 0, false],
    ];
    private const int FIRST_LINE_SOLD = 3;
    private const array HOME_LINES = [3, 4];
    private const array MOTOR_LINES = [5, 6];

    public function __construct(
        private int $customers,
        private int $seed,
    ) {
        if ($customers < 1) {
            throw new \InvalidArgumentException('An office has at least one customer.');
        }
    }

    /** @return iterable<Batch> each points only at objects of those before it */
    public function batches(): iterable
    {
        yield $this->batch($this->broker(...), 0, 1);
        yield $this->batch($this->broker(...), 1, self::REGIONS);
        yield $this->batch($this->broker(...), 1 + self::REGIONS, self::BROKERS - 1 - self::REGIONS);
        yield $this->batch($this->employee(...), 0, self::BROKERS * self::EMPLOYEES_OF_A_BROKER);
        yield $this->batch($this->insurer(...), 0, \count(self::INSURERS));
        yield $this->batch($this->line(...), 0, self::FIRST_LINE_SOLD);
        yield $this->batch($this->line(...), self::FIRST_LINE_SOLD, \count(self::LINES) - self::FIRST_LINE_SOLD);

        for ($first = 0; $first < $this->customers; $first += self::CUSTOMERS_IN_A_BATCH) {
            yield from $this->customersFrom($first, min(self::CUSTOMERS_IN_A_BATCH, $this->customers - $first));
        }
    }

    /** @param callable(int): NewObject $object */
    private function batch(callable $object, int $first, int $count): Batch
    {
        return new Batch(...array_map($object, range($first, $first + $count - 1)));
    }

    /** @return iterable<Batch> */
    private function customersFrom(int $first, int $count): iterable
    {
        $customers = $addresses = $contracts = $risks = $claims = [];

        for ($number = $first; $number < $first + $count; ++$number) {
            $dice = $this->dice(ObjectType::Customer, $number);
            $customers[] = $customer = $this->customer($number, $first, $dice);

            for ($part = 0, $parts = $dice->between(1, 3); $part < $parts; ++$part) {
                $addresses[] = $this->address($number * self::PARTS + $part, $customer, $part === 0);
            }

            for ($part = 0, $parts = $dice->between(0, 5); $part < $parts; ++$part) {
                $contract = $number * self::PARTS + $part;
                $line = $dice->between(self::FIRST_LINE_SOLD, \count(self::LINES) - 1);
                $contracts[] = $written = $this->contract($contract, $customer, $line);

                if (\in_array($line, self::MOTOR_LINES, true)) {
                    $risks[] = $this->motorRisk($contract);
                } elseif (\in_array($line, self::HOME_LINES, true)) {
                    $risks[] = $this->homeRisk($contract);
                }

                if ($dice->chance(15) && $written->content['status'] !== 'applied') {
                    $claims[] = $this->claim($contract, $number, $written->content['status'] === 'active');
                }
            }
        }

        foreach ([$customers, $addresses, $contracts, $risks, $claims] as $objects) {
            if ($objects !== []) {
                yield new Batch(...$objects);
            }
        }
    }

    private function broker(int $number): NewObject
    {
        $dice = $this->dice(ObjectType::Broker, $number);
        $parent = match (true) {
            $number === 0 => null,
            $number <= self::REGIONS => 0,
            default => 1 + intdiv($number - 1 - self::REGIONS, self::BROKERS_OF_A_REGION),
        };

        return $this->object(ObjectType::Broker, $number, [
            'name' => $number === 0 ? 'Head office' : \sprintf('Office %s %d', $dice->pick(self::LAST_NAMES), $number),
            'status' => $number > self::REGIONS && $dice->chance(15) ? 'paused' : 'active',
            'parent' => $parent === null ? null : $this->id(ObjectType::Broker, $parent),
            'joined_on' => $dice->daysAgo(1000, 5000)->format('Y-m-d'),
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
            'role' => $number % self::EMPLOYEES_OF_A_BROKER === 0 ? 'owner' : $dice->pick(['advisor', 'assistant', 'claims']),
            'active' => true,
            'broker' => $this->id(ObjectType::Broker, intdiv($number, self::EMPLOYEES_OF_A_BROKER)),
            'phones' => self::phonesOf($dice),
        ]);
    }

    private function insurer(int $number): NewObject
    {
        $dice = $this->dice(ObjectType::Insurer, $number);
        $name = self::INSURERS[$number];
        $site = strtolower($name) . '.example.com';

        return $this->object(ObjectType::Insurer, $number, [
            'name' => $name . ' Insurance (made up)',
            'website' => 'https://' . $site,
            'address' => self::addressOf($dice),
            'contacts' => [
                ['about' => 'applications', 'email' => 'applications@' . $site],
                ['about' => 'claims', 'email' => 'claims@' . $site],
            ],
        ]);
    }

    private function line(int $number): NewObject
    {
        [$name, $parent, $notice, $renews] = self::LINES[$number];

        return $this->object(ObjectType::InsuranceLine, $number, [
            'name' => $name,
            'parent' => $parent === null ? null : $this->id(ObjectType::InsuranceLine, $parent),
            'notice_months' => $notice,
            'renews' => $renews,
        ]);
    }

    private function customer(int $number, int $firstOfTheBatch, Dice $dice): NewObject
    {
        $broker = $dice->between(1, self::BROKERS - 1);
        $company = $dice->chance(20);
        $content = [
            'kind' => $company ? 'company' : 'person',
            'name' => $company
                ? \sprintf('%s %s %d', $dice->pick(self::BUSINESSES), $dice->pick(self::LAST_NAMES), $number)
                : $dice->pick(self::LAST_NAMES),
            'email' => \sprintf('customer%d@example.com', $number),
            'phones' => self::phonesOf($dice),
            'broker' => $this->id(ObjectType::Broker, $broker),
            'advisor' => $this->id(ObjectType::Employee, $broker * self::EMPLOYEES_OF_A_BROKER + $dice->between(0, self::EMPLOYEES_OF_A_BROKER - 1)),
            'customer_since' => $dice->daysAgo(30, 4000)->format('Y-m-d'),
            'tags' => $dice->some(['vip', 'newsletter', 'by phone only', 'referred']),
        ];
        $content += $company
            ? ['tax_number' => $dice->digits(10)]
            : ['first_name' => $dice->pick(self::FIRST_NAMES), 'born_on' => $dice->daysAgo(7000, 30_000)->format('Y-m-d')];

        // Another customer of the same batch may not have been written yet.
        if ($firstOfTheBatch > 0 && $dice->chance(25)) {
            $content['relations'] = [[
                'other' => $this->id(ObjectType::Customer, $dice->between(0, $firstOfTheBatch - 1)),
                'kind' => $company ? 'business' : $dice->pick(['spouse', 'child', 'parent', 'employer']),
                'same_household' => !$company && $dice->chance(50),
            ]];
        }

        return $this->object(ObjectType::Customer, $number, $content);
    }

    private function address(int $number, NewObject $customer, bool $main): NewObject
    {
        $dice = $this->dice(ObjectType::CustomerAddress, $number);
        $person = $customer->content['kind'] === 'person';

        return $this->object(ObjectType::CustomerAddress, $number, [
            'customer' => $customer->id->value,
            'kind' => match (true) {
                $main => $person ? 'home' : 'seat',
                default => $dice->pick([$person ? 'second_home' : 'branch', 'correspondence']),
            },
            ...self::addressOf($dice),
        ]);
    }

    private function contract(int $number, NewObject $customer, int $line): NewObject
    {
        $dice = $this->dice(ObjectType::Contract, $number);
        $status = $dice->pick(['applied', 'active', 'active', 'active', 'active', 'terminated', 'ended']);
        $start = $status === 'applied' ? $dice->daysAgo(-60, 0) : $dice->daysAgo(400, 3000);

        return $this->object(ObjectType::Contract, $number, [
            'policy_number' => $status === 'applied' ? null : \sprintf('P-%s-%08d', $dice->digits(3), $number),
            'customer' => $customer->id->value,
            'broker' => $customer->content['broker'],
            'insurer' => $this->id(ObjectType::Insurer, $dice->between(0, \count(self::INSURERS) - 1)),
            'line' => $this->id(ObjectType::InsuranceLine, $line),
            'status' => $status,
            'starts_on' => $start->format('Y-m-d'),
            'ends_on' => ($status === 'ended' ? $dice->daysAgo(1, 300) : $start->modify('+10 years'))->format('Y-m-d'),
            'covers' => self::LINES[$line][0] . ' of the customer',
            'premium' => $dice->between(4000, 250_000) / 100,
            'payment' => [
                'frequency' => $dice->pick(['yearly', 'half_yearly', 'quarterly', 'monthly']),
                'method' => $dice->pick(['direct_debit', 'transfer']),
            ],
            'termination' => $status !== 'terminated' ? null : [
                'reason' => $dice->pick(['customer', 'insurer', 'risk_gone', 'not_paid', 'replaced']),
                'on' => $dice->daysAgo(1, 300)->format('Y-m-d'),
            ],
        ]);
    }

    private function motorRisk(int $contract): NewObject
    {
        $dice = $this->dice(ObjectType::MotorRisk, $contract);
        [$make, $model] = $dice->pick(self::CARS);

        return $this->object(ObjectType::MotorRisk, $contract, [
            'contract' => $this->id(ObjectType::Contract, $contract),
            'plate' => 'LU ' . $dice->digits(5),
            'make' => $make,
            'model' => $model,
            'first_registered_on' => $dice->daysAgo(300, 6000)->format('Y-m-d'),
            'annual_mileage' => $dice->between(3, 40) * 1000,
            'no_claims_years' => $dice->between(0, 30),
            'cover' => $dice->pick(['liability', 'partial', 'full']),
        ]);
    }

    private function homeRisk(int $contract): NewObject
    {
        $dice = $this->dice(ObjectType::HomeRisk, $contract);

        return $this->object(ObjectType::HomeRisk, $contract, [
            'contract' => $this->id(ObjectType::Contract, $contract),
            'building' => $dice->pick(['house', 'flat', 'flat', 'farm']),
            'built_in' => $dice->between(1900, 2025),
            'living_area' => $dice->between(250, 3000) / 10,
            'insured_sum' => $dice->between(50, 900) * 1000,
            'extras' => $dice->some(['glass', 'flood', 'bicycle', 'solar_panels']),
        ]);
    }

    private function claim(int $contract, int $customer, bool $contractGoesOn): NewObject
    {
        $dice = $this->dice(ObjectType::Claim, $contract);
        $status = $dice->pick(['open', 'paid', 'paid', 'rejected']);
        // Contracts begin at least 400 days ago, and end or are terminated in the last 300.
        $happened = $dice->daysAgo($contractGoesOn ? 20 : 310, 390);
        $reported = $happened->modify(\sprintf('+%d hours', $dice->between(8, 200)));
        $events = [['at' => $reported->format(\DATE_RFC3339), 'kind' => 'reported', 'note' => 'By phone.']];

        if ($status !== 'open') {
            $events[] = [
                'at' => $reported->modify('+10 days')->format(\DATE_RFC3339),
                'kind' => $status === 'paid' ? 'payment' : 'closed',
            ];
        }

        return $this->object(ObjectType::Claim, $contract, [
            'number' => \sprintf('C-%d-%d', $customer, $contract),
            'contract' => $this->id(ObjectType::Contract, $contract),
            'handler' => $this->id(ObjectType::Employee, $dice->between(0, self::BROKERS * self::EMPLOYEES_OF_A_BROKER - 1)),
            'status' => $status,
            'happened_on' => $happened->format('Y-m-d'),
            'reported_at' => $reported->format(\DATE_RFC3339),
            'description' => 'A generated claim.',
            'reserve' => $status === 'open' ? $dice->between(100, 20_000) : null,
            'paid' => $status === 'paid' ? $dice->between(10_000, 1_500_000) / 100 : null,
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
