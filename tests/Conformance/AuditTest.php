<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleType;
use App\Application\Objects\AuditEntry;
use App\Application\PageSize;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Infrastructure\Persistence\DbalAuditReader;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\ObjectQueryCompiler;

final class AuditTest extends ObjectsConformanceTestCase
{
    public function testEveryChangeSaysWhoMadeItAndWhichFieldsItTouched(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'number', 'kind' => 'integer'], ['name' => 'note', 'kind' => 'text'], ['name' => 'paid', 'kind' => 'boolean']], versioned: true, audited: true);

        // WHEN
        $this->write($this->connection, 'order', 1, '{"number": 1, "paid": false}', 'anna', '10:00:00');
        $this->write($this->connection, 'order', 2, '{}', 'zoe', '10:30:00');
        $this->write($this->connection, 'order', 1, '{"number": 1, "note": "a"}', 'jan', '11:00:00');
        $this->write($this->connection, 'order', 1, '{"number": 1, "note": "a"}', 'ewa', '12:00:00');
        $this->restore('order', 1, 1, 'ola', '13:00:00');

        // THEN
        self::assertSame([
            [4, 'restore', 3, 'ola', '12:00', ['note', 'paid']],
            [3, 'update', 2, 'jan', '10:00', ['note', 'paid']],
            [1, 'create', 1, 'anna', '09:00', ['number', 'paid']],
        ], $this->audit($type, 1));
        self::assertSame([[2, 'create', 1, 'zoe', '09:30', []]], $this->audit($type, 2));
    }

    public function testATypeThatIsNotAuditedDoesNotSayWhoChangedWhat(): void
    {
        // GIVEN
        $this->define('order', [['name' => 'number', 'kind' => 'integer']], versioned: true);

        // WHEN
        $this->write($this->connection, 'order', 1, '{"number": 1}');

        // THEN
        self::assertEquals([[1, null, null]], $this->connection->fetchAllNumeric('SELECT rev, created_by, fields FROM data_order_changes'));
    }

    public function testThePageBeginsBeforeTheCursor(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'number', 'kind' => 'integer']], audited: true);
        $this->write($this->connection, 'order', 2, '{"number": 1}');

        foreach (range(1, 12) as $number) {
            $this->write($this->connection, 'order', 1, \sprintf('{"number": %d}', $number));
        }

        // THEN
        self::assertSame([13, 12, 11], array_column($this->audit($type, 1, 2), 0));
        self::assertSame([10, 9, 8], array_column($this->audit($type, 1, 2, 11), 0));
        self::assertSame([], $this->audit($type, 1, 2, 2));
        self::assertCount(12, $this->audit($type, 1, before: \PHP_INT_MAX));
    }

    /** @return list<array{int, string, int, string, string, list<string>}> */
    private function audit(Type $type, int $number, int $size = 100, ?int $before = null): array
    {
        $entries = new DbalAuditReader($this->connection, new ObjectQueryCompiler($this->connection), new DbalTypeRepository($this->connection, new TypeDefinitionParser()))->list(VisibleType::everything($type), new ObjectId(self::id($number)), new PageSize($size), $before === null ? null : new ChangeNumber($before));

        return array_values(array_map(static fn(AuditEntry $entry): array => [
            $entry->change->value,
            $entry->operation->value,
            $entry->revision->value,
            $entry->authorship->by->value,
            $entry->authorship->at->format('H:i'),
            self::sorted(array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($entry->fields, false))),
        ], iterator_to_array($entries)));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
