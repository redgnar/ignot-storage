<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleType;
use App\Application\Objects\RevisionSummary;
use App\Application\PageSize;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeDefinitionParser;
use App\Infrastructure\Persistence\DbalRevisionReader;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\ObjectQueryCompiler;

final class ReadRevisionsTest extends ObjectsConformanceTestCase
{
    public function testARevisionIsReadAsItWasWritten(): void
    {
        // GIVEN
        $type = $this->define('order', [
            ['name' => 'text', 'kind' => 'text'],
            ['name' => 'integer', 'kind' => 'integer'],
            ['name' => 'decimal', 'kind' => 'decimal', 'precision' => 15, 'scale' => 2],
            ['name' => 'date', 'kind' => 'date'],
            ['name' => 'moment', 'kind' => 'datetime'],
            ['name' => 'boolean', 'kind' => 'boolean'],
            ['name' => 'choice', 'kind' => 'choice', 'options' => ['a', '1']],
            ['name' => 'address', 'kind' => 'external_address'],
            ['name' => 'nothing', 'kind' => 'text'],
        ], versioned: true);
        $written = '{"text":"żółć 😀\u0001\n\\\\ ","integer":9223372036854775807,"decimal":9999999999999.99,"date":"0001-01-01","moment":"9999-12-31T23:59:59Z","boolean":false,"choice":"1","address":"https://example.com/ą"}';
        $this->write($this->connection, 'order', 1, $written, 'anna', '10:00:00');
        $this->write($this->connection, 'order', 1, '{}', 'jan', '11:00:00');
        $id = new ObjectId(self::id(1));

        // WHEN
        $first = new DbalRevisionReader($this->connection, new ObjectQueryCompiler($this->connection), new DbalTypeRepository($this->connection, new TypeDefinitionParser()))->find(VisibleType::everything($type), $id, new RevisionNumber(1))?->revision;
        $second = new DbalRevisionReader($this->connection, new ObjectQueryCompiler($this->connection), new DbalTypeRepository($this->connection, new TypeDefinitionParser()))->find(VisibleType::everything($type), $id, new RevisionNumber(2))?->revision;
        $listed = new DbalRevisionReader($this->connection, new ObjectQueryCompiler($this->connection), new DbalTypeRepository($this->connection, new TypeDefinitionParser()))->list(VisibleType::everything($type), $id, new PageSize(2), null);

        // THEN
        self::assertSame($written, $first?->content?->toJson());
        self::assertSame(['anna', '2026-12-29T09:00:00+00:00'], [$first->authorship->by->value, $first->authorship->at->format(\DATE_ATOM)]);
        self::assertSame('{}', $second?->content?->toJson());
        self::assertSame(['2026-12-29T10:00:00+00:00', '2026-12-29T09:00:00+00:00'], array_values(array_map(static fn(RevisionSummary $summary): string => $summary->authorship->at->format(\DATE_ATOM), iterator_to_array($listed))));
    }

    public function testTheRevisionsOfTheObjectAreListedNewestFirst(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'number', 'kind' => 'integer']], versioned: true);
        $this->write($this->connection, 'order', 2, '{"number": 1}');

        foreach (range(1, 12) as $number) {
            $this->write($this->connection, 'order', 1, \sprintf('{"number": %d}', $number));
        }

        $revisions = new DbalRevisionReader($this->connection, new ObjectQueryCompiler($this->connection), new DbalTypeRepository($this->connection, new TypeDefinitionParser()));
        $numbers = static fn(int $size, ?int $before): array => array_map(
            static fn(RevisionSummary $summary): int => $summary->number->value,
            iterator_to_array($revisions->list(VisibleType::everything($type), new ObjectId(self::id(1)), new PageSize($size), $before === null ? null : new RevisionNumber($before))),
        );

        // THEN
        self::assertSame([12, 11, 10], $numbers(2, null));
        self::assertSame([4, 3, 2, 1], $numbers(100, 5));
        self::assertSame([], $numbers(100, 1));
        self::assertNull($revisions->find(VisibleType::everything($type), new ObjectId(self::id(2)), new RevisionNumber(2)));
        self::assertNull($revisions->find(VisibleType::everything($type), new ObjectId(self::id(1)), new RevisionNumber(RevisionNumber::MAX)));
    }
}
