<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\FindAffectedProfiles;
use App\Application\Migrations\DryRunReport;
use App\Application\Migrations\FailedObject;
use App\Application\Migrations\Formula\FormulaParser;
use App\Application\Migrations\OutsideChecks;
use App\Application\Migrations\PlanMigration;
use App\Application\Migrations\TryMigration;
use App\Application\Types\GetType;
use App\Application\Types\ReferencedTypes;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\StoredFile;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Infrastructure\Persistence\DbalProfileRepository;
use App\Infrastructure\Persistence\DbalReferenceTargets;
use App\Infrastructure\Persistence\DbalReferrerReader;
use App\Infrastructure\Persistence\DbalTypeRepository;
use Ingot\Error\MappingError;
use Symfony\Component\Clock\MockClock;

final class TryMigrationTest extends ObjectsConformanceTestCase
{
    /** The same objects get the same answer from every database, down to the digits and the time zones. */
    public function testEveryDatabaseGivesTheSameAnswer(): void
    {
        // GIVEN
        $this->define('unit', [['name' => 'title', 'kind' => 'text']]);
        $this->write($this->connection, 'unit', 1, '{}');
        $type = $this->define('contract', [
            ['name' => 'n', 'kind' => 'decimal', 'precision' => 15, 'scale' => 3], ['name' => 'at', 'kind' => 'datetime'], ['name' => 'code', 'kind' => 'text'], ['name' => 'scan', 'kind' => 'file'],
            ['name' => 'place', 'kind' => 'structure', 'fields' => [['name' => 'town', 'kind' => 'text']]],
            ['name' => 'rows', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'structure', 'fields' => [self::described(['name' => 'a', 'kind' => 'text']), self::described(['name' => 'b', 'kind' => 'boolean'])]]],
        ]);
        $scan = StoredFile::upload(new FileId(self::id(1)), new FieldPath('scan'), new FileFacts(new FileName('a.pdf'), new MediaType('application/pdf'), new FileSize(3), new FileHash(str_repeat('a', 64))), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-31')));
        $scan->complete();
        new DbalFileRepository($this->connection)->add($type, $scan);
        $this->write($this->connection, 'contract', 1, \sprintf('{"n":123456789012,"at":"2026-01-01T00:30:00+01:00","code":"%s","scan":"%s","place":{"town":"Łódź"},"rows":[{"a":"1","b":true},{"a":"2"}]}', self::id(1), self::id(1)));
        $this->write($this->connection, 'contract', 2, \sprintf('{"n":0.125,"at":"2026-06-30T23:59:59Z","code":"%s","rows":[{"a":"x"}]}', self::id(2)));
        $this->write($this->connection, 'contract', 3, '{}');

        // WHEN
        $report = $this->try([
            ['name' => 'n', 'kind' => 'integer'], ['name' => 'on', 'kind' => 'date'], ['name' => 'of', 'kind' => 'reference', 'to' => 'unit'], ['name' => 'scan', 'kind' => 'file', 'max_size' => 2],
            ['name' => 'town', 'kind' => 'choice', 'options' => ['Łódź']], ['name' => 'label', 'kind' => 'text'],
            ['name' => 'rows', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'structure', 'fields' => [self::described(['name' => 'a', 'kind' => 'integer']), self::described(['name' => 'b', 'kind' => 'text', 'max_length' => 4])]]],
        ], [
            ['cast' => ['field' => 'n']], ['rename' => ['from' => 'at', 'to' => 'on']], ['cast' => ['field' => 'on']], ['remove' => ['field' => 'code']], ['set' => ['field' => 'of', 'value' => 'old.code']], ['cast' => ['field' => 'scan']],
            ['move' => ['from' => 'place.town', 'to' => 'town']], ['cast' => ['field' => 'town']], ['remove' => ['field' => 'place']],
            ['set' => ['field' => 'label', 'value' => 'old.n ~ " " ~ old.at ~ (old.place.town == "Łódź" ? "" : null)']], ['cast' => ['field' => 'rows.a']], ['cast' => ['field' => 'rows.b']],
        ]);

        // THEN
        self::assertSame([
            1 => ['/scan migration.file_not_allowed'],
            2 => ['/n mapping.type', '/rows/0/a mapping.type'],
        ], self::failures($report));
        self::assertSame([3, 1, false], [$report->lookedAt(), $report->passed, $report->more]);
    }

    public function testReferencesAreLookedForWithoutWaitingForAnybody(): void
    {
        // GIVEN
        $this->define('unit', [['name' => 'title', 'kind' => 'text']]);
        $this->write($this->connection, 'unit', 1, '{}');
        $this->write($this->connection, 'unit', 2, '{}');
        $this->delete($this->connection, 'unit', 2);
        $this->define('contract', [['name' => 'code', 'kind' => 'text']]);

        foreach ([1, 2, 3] as $number) {
            $this->write($this->connection, 'contract', $number, \sprintf('{"code":"%s"}', self::id($number)));
        }

        $other = $this->otherConnection();
        $other->beginTransaction();
        self::repository($other)->lock($this->type('unit'), new ObjectIds(new ObjectId(self::id(1))), true);

        // WHEN
        $report = $this->try(
            [['name' => 'code', 'kind' => 'text'], ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit']],
            [['set' => ['field' => 'unit', 'value' => 'old.code']]],
        );
        $other->rollBack();
        $other->close();

        // THEN
        self::assertSame([2 => ['/unit object.no_such_target'], 3 => ['/unit object.no_such_target']], self::failures($report));
    }

    /** One page of them has more values than are read at once. */
    public function testObjectsWithLongListsAreLookedAtInSmallerPortions(): void
    {
        // GIVEN
        $inner = static fn(string $kind): array => array_map(static fn(int $one): array => self::described(['name' => 'f' . $one, 'kind' => $kind]), range(1, 10));
        $fields = static fn(string $kind): array => [['name' => 'rows', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'structure', 'fields' => $inner($kind)]]];
        $this->define('contract', $fields('integer'));
        $json = json_encode(['rows' => array_fill(0, 1000, array_fill_keys(array_map(static fn(int $one): string => 'f' . $one, range(1, 10)), 1))], \JSON_THROW_ON_ERROR);
        array_map(fn(int $number): bool => $this->write($this->connection, 'contract', $number, $json), range(1, 12));

        // WHEN
        $report = $this->try($fields('text'), array_map(static fn(int $one): array => ['cast' => ['field' => 'rows.f' . $one]], range(1, 10)));

        // THEN
        self::assertSame([12, 12, false], [$report->lookedAt(), $report->passed, $report->more]);
    }

    /** Together they are more than a worker has room for. */
    public function testObjectsWithLongTextsAreLookedAtInSmallerPortions(): void
    {
        // GIVEN
        $this->define('contract', [['name' => 'a', 'kind' => 'text']]);
        $json = \sprintf('{"a":"%s"}', str_repeat('😀', 1_000_000));
        // The connection of the kernel keeps every statement, to be looked at in a browser.
        $own = $this->otherConnection();
        array_map(fn(int $number): bool => $this->write($own, 'contract', $number, $json), range(1, 21));
        $own->close();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        // WHEN
        $report = $this->try([['name' => 'b', 'kind' => 'text']], [['rename' => ['from' => 'a', 'to' => 'b']]]);

        // THEN
        self::assertSame([21, 21, false], [$report->lookedAt(), $report->passed, $report->more]);
        self::assertLessThan(60_000_000, memory_get_peak_usage() - $before);
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<array<string, array<string, string>>> $steps
     */
    private function try(array $fields, array $steps): DryRunReport
    {
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        $definition = ['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), $fields)];
        $request = new MigrationDocuments(new TypeDefinitionParser())->parse(json_encode(['definition' => $definition, 'steps' => $steps, 'dry_run' => true], \JSON_THROW_ON_ERROR));

        return new TryMigration(
            new GetType($types),
            new PlanMigration(new FormulaParser(), new ReferencedTypes($types, new DbalReferrerReader($this->connection, $types))),
            self::reader($this->connection),
            new OutsideChecks(new DbalReferenceTargets($this->connection)),
            new FindAffectedProfiles(new DbalProfileRepository($this->connection, new AccessDocuments())),
            new MockClock(),
        )(new TypeName('contract'), $request);
    }

    /** @return array<int, list<string>> what is wrong with each object, by its number */
    private static function failures(DryRunReport $report): array
    {
        return array_combine(
            array_map(static fn(FailedObject $one): int => (int) substr($one->id->value, -12), $report->failedObjects),
            array_map(static fn(FailedObject $one): array => array_map(static fn(MappingError $finding): string => $finding->pointer->toString() . ' ' . $finding->code, $one->findings->errors), $report->failedObjects),
        );
    }
}
