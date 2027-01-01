<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\ValueHolders;
use App\Application\Objects\TakenValues;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

final class UniqueValuesTest extends ObjectsConformanceTestCase
{
    private const array FIELDS = [
        ['name' => 'number', 'kind' => 'text', 'max_length' => 40, 'filterable' => true],
        ['name' => 'unit', 'kind' => 'text', 'max_length' => 20, 'filterable' => true],
        ['name' => 'file_number', 'kind' => 'integer', 'filterable' => true],
        ['name' => 'note', 'kind' => 'text'],
    ];

    private const array UNIQUE = [['number'], ['unit', 'file_number']];

    /** @param bool $isSeen false when the other one wrote after the values were looked for */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testNoTwoObjectsHaveTheSameValues(bool $isSeen): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, unique: self::UNIQUE);
        $holders = $isSeen ? null : self::nobody();
        $this->store(1, '{"number":"A-1","unit":"north","file_number":7}');
        $this->store(2, '{"number":"A-2","unit":"north","file_number":8}');

        // WHEN
        $refusals = [
            $this->refusal(fn() => $this->store(3, '{"number":"A-1"}', $holders)),
            $this->refusal(fn() => $this->store(3, '{"unit":"north","file_number":8}', $holders)),
            $this->refusal(fn() => $this->store(3, '{"number":"A-1","unit":"north","file_number":8}', $holders)),
            $this->refusal(fn() => $this->store(1, '{"number":"A-2","unit":"north","file_number":7}', $holders)),
        ];

        // THEN
        self::assertSame([['/number 1'], ['/unit 2'], ['/number 1', '/unit 2'], ['/number 2']], $refusals);
        self::assertSame(['{"number":"A-1","unit":"north","file_number":7}', null], [$this->contentOf('contract', 1), $this->contentOf('contract', 3)]);
    }

    public function testAnObjectIsNotInItsOwnWayAndGivesItsValuesBack(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, versioned: true, unique: self::UNIQUE);
        $this->store(1, '{"number":"A-1","unit":"north","file_number":7}');

        // WHEN
        $this->store(1, '{"number":"A-1","unit":"north","file_number":7,"note":"new"}');
        $this->store(1, '{"number":"A-2","unit":"north","file_number":7}');
        $this->store(2, '{"number":"A-1"}');
        $this->delete($this->connection, 'contract', 1);
        $this->store(3, '{"number":"A-2"}');

        // THEN
        self::assertSame(['/number 2'], $this->refusal(fn() => $this->restore('contract', 1, 1, 'anna', '15:00:00')));
        self::assertSame(['/number 3'], $this->refusal(fn() => $this->restore('contract', 1, 3, 'anna', '15:00:00')));
        self::assertNull($this->contentOf('contract', 1));

        // WHEN
        $this->delete($this->connection, 'contract', 3);

        // THEN
        self::assertSame(5, $this->restore('contract', 1, 3, 'anna', '15:00:00'));
        self::assertSame(['/number 1'], $this->refusal(fn() => $this->store(4, '{"number":"A-2"}')));
    }

    public function testWhoHasNoValueInOneOfTheFieldsIsNotCompared(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, unique: self::UNIQUE);

        foreach ([null, self::nobody()] as $index => $holders) {
            foreach (['{}', '{"unit":"north"}', '{"file_number":7}'] as $number => $json) {
                // WHEN
                $created = [$this->store(100 * $index + 10 * $number + 1, $json, $holders), $this->store(100 * $index + 10 * $number + 2, $json, $holders)];

                // THEN
                self::assertSame([true, true], $created);
            }
        }
    }

    /** @param array<string, mixed> $field */
    #[DataProvider('pairs')]
    public function testValuesAreComparedExactly(array $field, string $one, string $other, bool $areSame): void
    {
        // GIVEN
        $this->define('unit', [['name' => 'title', 'kind' => 'text']]);
        $this->write($this->connection, 'unit', 1, '{}');
        $this->write($this->connection, 'unit', 2, '{}');
        $this->define('contract', [['name' => 'value', 'filterable' => true] + $field], unique: [['value']]);
        $expected = $areSame ? ['/value 1'] : null;
        $this->store(1, \sprintf('{"value":%s}', $one));

        // WHEN
        $refusals = [
            $this->refusal(fn() => $this->store(2, \sprintf('{"value":%s}', $other))),
            $this->refusal(fn() => $this->store(3, \sprintf('{"value":%s}', $areSame ? $other : $one), self::nobody())),
        ];
        $shared = $this->refusal(fn() => $this->store(4, \sprintf('{"value":%s}', $one)));

        // THEN
        self::assertSame([[$expected, ['/value 1']], ['/value 1']], [$refusals, $shared]);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, bool}> */
    public static function pairs(): iterable
    {
        $text = ['kind' => 'text', 'max_length' => 20];
        $decimal = ['kind' => 'decimal', 'precision' => 15, 'scale' => 2];

        yield 'the same text' => [$text, '"A-1"', '"A-1"', true];
        yield 'another case' => [$text, '"A-1"', '"a-1"', false];
        yield 'a space at the end' => [$text, '"A-1"', '"A-1 "', false];
        yield 'an accent' => [$text, '"lodz"', '"łódź"', false];
        yield 'an accent in two characters' => [$text, '"\u00e9"', '"e\u0301"', false];
        yield 'a text and an empty one' => [$text, '""', '" "', false];
        yield 'two empty ones' => [$text, '""', '""', true];
        yield 'a text that looks like a number' => [$text, '"1"', '"01"', false];
        yield 'a number with another scale' => [$decimal, '1.5', '1.50', true];
        yield 'numbers that differ in the last digit' => [$decimal, '1234567890123.45', '1234567890123.46', false];
        yield 'whole numbers' => [['kind' => 'integer'], '9007199254740992', '9007199254740993', false];
        yield 'a moment elsewhere' => [['kind' => 'datetime'], '"2026-12-31T23:30:00+01:00"', '"2026-12-31T22:30:00Z"', true];
        yield 'another second' => [['kind' => 'datetime'], '"2026-12-31T22:30:00Z"', '"2026-12-31T22:30:01Z"', false];
        yield 'dates' => [['kind' => 'date'], '"2026-12-31"', '"2026-12-31"', true];
        yield 'yes and no' => [['kind' => 'boolean'], 'true', 'false', false];
        yield 'choices' => [['kind' => 'choice', 'options' => ['a', 'A']], '"a"', '"A"', false];
        yield 'references' => [['kind' => 'reference', 'to' => 'unit'], \sprintf('"%s"', self::id(1)), \sprintf('"%s"', self::id(1)), true];
        yield 'references to two' => [['kind' => 'reference', 'to' => 'unit'], \sprintf('"%s"', self::id(1)), \sprintf('"%s"', self::id(2)), false];
    }

    /** @param bool $keeps whether the first writer commits */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testOneOfTwoWritersAtTheSameMomentIsRefused(bool $keeps): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, unique: self::UNIQUE);
        $first = new Process(['php', '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $connection = Doctrine\DBAL\DriverManager::getConnection((new Doctrine\DBAL\Tools\DsnParser(['postgresql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'sqlite' => 'pdo_sqlite']))->parse($argv[1]));
            $type = (new App\Infrastructure\Persistence\DbalTypeRepository($connection, new App\Domain\Types\TypeDefinitionParser()))->find(new App\Domain\Types\TypeName('contract'));
            $objects = new App\Infrastructure\Persistence\DbalObjectRepository($connection, new App\Infrastructure\Persistence\DbalObjectReader($connection, new App\Infrastructure\Persistence\ObjectQueryCompiler($connection)));
            $content = App\Domain\Objects\ObjectContentParser::parse($type->definition->fields, '{"number":"A-1"}');
            $object = App\Domain\Objects\DataObject::create(new App\Domain\Objects\ObjectId($argv[2]), $content, new App\Domain\Objects\Authorship(new App\Domain\Objects\CallerIdentity('first'), new DateTimeImmutable('2026-12-31')));
            try {
                (new App\Infrastructure\Persistence\DbalWriteTransaction($connection))->run(static function () use ($objects, $type, $object, $argv): void {
                    $objects->save($type, $object);
                    echo 'written';
                    usleep(600_000);
                    $argv[3] === 'yes' || throw new RuntimeException('Not kept.');
                });
            } catch (RuntimeException) {
            }
            PHP, (string) getenv('DATABASE_URL'), self::id(1), $keeps ? 'yes' : 'no']);
        $first->start();
        $first->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'written'));

        // WHEN
        $refusal = $this->refusal(fn() => $this->store(2, '{"number":"A-1"}'));
        $first->wait();

        // THEN
        self::assertSame('written', $first->getOutput(), $first->getErrorOutput());
        self::assertSame($keeps ? ['/number 1'] : null, $refusal);
        self::assertSame($keeps ? null : '{"number":"A-1"}', $this->contentOf('contract', 2));
    }

    public function testWhoeverComesFirstWinsAndNobodyElseGetsAnError(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, unique: self::UNIQUE);
        $other = $this->otherConnection();
        $written = [];
        $meanwhile = function () use ($other, &$written): void {
            try {
                $written[] = $this->write($other, 'contract', 2, '{"number":"A-1"}');
            } catch (WriteInterrupted) {
                $written[] = false;
            }
        };

        // WHEN
        $refusal = $this->refusal(fn() => $this->write($this->connection, 'contract', 1, '{"number":"A-1"}', meanwhile: $meanwhile, holders: self::nobody()));

        // THEN
        $isAlone = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        self::assertSame([[!$isAlone], $isAlone ? null : ['/number 2']], [$written, $refusal]);
        $other->close();
    }

    public function testTwoObjectsOfOneTransactionDoNotShareAValueEither(): void
    {
        // GIVEN
        $type = $this->define('contract', self::FIELDS, unique: self::UNIQUE);
        $save = self::saveObject($this->connection);
        $object = static fn(int $number): DataObject => DataObject::create(new ObjectId(self::id($number)), ObjectContentParser::parse($type->definition->fields, '{"number":"A-1"}'), new Authorship(new CallerIdentity('somebody'), new \DateTimeImmutable('2026-12-31')));

        // WHEN
        $refusal = $this->refusal(fn() => new DbalWriteTransaction($this->connection)->run(static function () use ($save, $type, $object): void {
            $save($type, $object(1));
            $save($type, $object(2));
        }));

        // THEN
        self::assertSame([['/number 1'], null], [$refusal, $this->contentOf('contract', 1)]);
    }

    public function testNoMessageHasAValueOfAnObject(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, unique: self::UNIQUE);
        $this->store(1, '{"number":"secret-1"}');

        try {
            // WHEN
            $this->store(2, '{"number":"secret-1"}', self::nobody());
            self::fail('It was accepted.');
        } catch (ValueTaken $refusal) {
            // THEN
            self::assertStringNotContainsString('secret', (string) $refusal);
            self::assertNull($refusal->getPrevious());

            foreach ($refusal->values as $value) {
                self::assertSame(\sprintf('The object "%s" has the same value in "number".', self::id(1)), $value->finding()->message);
            }
        }
    }

    public function testAnIndexThatIsGoneIsFound(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, unique: [['number']]);

        foreach ($this->connection->createSchemaManager()->introspectTable('data_contract_v1')->getIndexes() as $index) {
            if ($index->isUnique() && !$index->isPrimary()) {
                // WHEN
                $this->connection->executeStatement('DROP INDEX ' . $index->getName() . ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' ON data_contract_v1' : ''));
            }
        }

        // THEN
        $this->differences = ['Missing index of data_contract_v1 (number)'];
        self::assertSame($this->differences, $this->differences());

        // WHEN
        $this->changeType(self::definitionOf('contract', self::FIELDS, unique: [['number']]));

        // THEN
        $this->differences = [];
        self::assertSame([], $this->differences());
    }

    private function store(int $number, string $json, ?ValueHolders $holders = null, ?Connection $connection = null): bool
    {
        return $this->write($connection ?? $this->connection, 'contract', $number, $json, holders: $holders);
    }

    /**
     * @param \Closure(): mixed $write
     *
     * @return list<string>|null the places, each with the number of the object that has the value, or null when nothing was refused
     */
    private function refusal(\Closure $write): ?array
    {
        try {
            $write();

            return null;
        } catch (ValueTaken $refusal) {
            $found = [];

            foreach ($refusal->values as $value) {
                self::assertSame('object.value_taken', $value->finding()->code);
                $found[] = $value->finding()->pointer->toString() . ' ' . (int) substr($value->holder->value, -12);
            }

            return $found;
        }
    }

    /** As if the others had not committed yet when somebody looked. */
    private static function nobody(): ValueHolders
    {
        return new class implements ValueHolders {
            public function of(Type $type, ObjectId $id, ObjectContent $content): TakenValues
            {
                return new TakenValues();
            }
        };
    }
}
