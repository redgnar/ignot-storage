<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\PageSize;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Readers;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/** Every test ends with a look at all the folded columns, see notFolded(). */
final class ChangeSearchTest extends ObjectsConformanceTestCase
{
    private const string EVERYWHERE = "name contains '%1\$s' and place.city contains '%1\$s' and words contains '%1\$s' and parts.note contains '%1\$s'";

    public function testWhatIsThereAlreadyIsFoundAfterwards(): void
    {
        // GIVEN
        $this->define('unit', self::fields(false));
        $words = array_map(static fn(int $number): string => 'Żółw ' . $number, range(1, 900));

        // More entries than one portion has, and one that ends within a list.
        foreach ([1, 2, 3] as $number) {
            $this->store($number, 'Łódź ' . $number, $words);
        }

        $this->write($this->connection, 'unit', 4, '{}');

        // WHEN
        $type = $this->changeType(self::definition(true));

        // THEN
        self::assertSame('1.1', $type->version->toString());
        self::assertSame([], $this->notFolded());
        self::assertSame([1, 2, 3], $this->found(\sprintf(self::EVERYWHERE, 'lodz')));
        self::assertSame([1, 2, 3], $this->found("words contains 'zolw 900'"));
        self::assertSame([4], $this->found("not (name contains 'lodz')"));
    }

    public function testWhatIsSwitchedOffLeavesNothing(): void
    {
        // GIVEN
        $this->define('book', self::fields(false));
        $this->define('unit', self::fields(true));
        $this->store(1, 'Łódź');
        $former = $this->type('unit');

        // WHEN
        $this->changeType(self::definition(false));

        // THEN
        self::assertSame($this->tables('book'), $this->tables('unit'));

        try {
            $this->found("name contains 'lodz'");
            self::fail('It was searched.');
        } catch (QueryNotValid $refusal) {
            self::assertSame('query.not_searchable', $refusal->findings[0]->code);
        }

        // WHEN
        $this->store(1, 'Lublin');
        $this->changeType(self::definition(true));

        // THEN
        self::assertSame([[], [1]], [$this->found("name contains 'lodz'"), $this->found(\sprintf(self::EVERYWHERE, 'LUBLIN'))]);

        // WHEN
        $this->changeType(self::definition(false));
        $query = ObjectQuery::page(VisibleType::everything($former), $former->definition->fields, FilterParser::parse("name contains 'a'", $former->definition->fields), new ObjectSort(), new PageSize(1), null);

        // THEN
        $this->expectException(TypeChangedMeanwhile::class);
        self::reader($this->connection)->read($query);
    }

    public function testWhatWasInterruptedAtAnyStatementIsFinishedByRepeatingIt(): void
    {
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $this->define('book', self::fields(true));
        $versions = [];

        for ($statements = 0; !\in_array('finished', $versions, true); ++$statements) {
            // GIVEN
            $this->define('unit', self::fields(false));
            $this->store(1, 'Łódź');
            $this->store(2, 'Żółw');
            $breaking->statementsLeft = $statements;

            // WHEN
            try {
                $this->changeType(self::definition(true), $breaking);
                $finished = true;
            } catch (\RuntimeException $exception) {
                self::assertSame('Interrupted.', $exception->getMessage());
                $finished = false;
            }

            $breaking->close();
            $breaking->statementsLeft = null;
            $versions[] = $finished ? 'finished' : $this->type('unit')->version->toString();
            // Those who know one of the definitions go on.
            $this->store(2, 'Gęś');
            $this->store(3, 'Gęsi');
            $this->changeType(self::definition(true));

            // THEN
            self::assertSame($this->tables('book'), $this->tables('unit'), \sprintf('After %d statements.', $statements));
            self::assertSame([], $this->notFolded(), \sprintf('After %d statements.', $statements));
            self::assertSame([[1], [], [2, 3]], [$this->found(\sprintf(self::EVERYWHERE, 'lodz')), $this->found("name contains 'zolw'"), $this->found(\sprintf(self::EVERYWHERE, 'ges'))]);
            $this->forgetType('unit');
        }

        self::assertSame('1.0', $versions[0]);
        self::assertGreaterThan(10, \count($versions));
    }

    public function testWhatASwitchOffLeftBehindIsNotTakenForTheTexts(): void
    {
        // GIVEN
        $this->define('unit', self::fields(true));
        $this->store(1, 'Łódź');
        $columns = ['data_unit_v1' => 'name', 'data_unit_v1_place' => 'city', 'data_unit_v1_words' => 'value', 'data_unit_v1_parts' => 'note'];
        $this->changeType(self::definition(false));

        foreach ($columns as $table => $column) {
            $this->connection->executeStatement(\sprintf('ALTER TABLE %s ADD COLUMN _folded_%s TEXT', $table, $column));
            $this->connection->executeStatement(\sprintf("UPDATE %s SET _folded_%s = 'lodz'", $table, $column));
        }

        $this->store(1, 'Żółw');

        // WHEN
        $this->changeType(self::definition(true));

        // THEN
        self::assertSame([[], [1]], [$this->found("name contains 'lodz'"), $this->found(\sprintf(self::EVERYWHERE, 'zolw'))]);
    }

    public function testObjectsAreWrittenBesideEveryStep(): void
    {
        // GIVEN
        $this->define('unit', self::fields(false));

        foreach (range(1, 5) as $number) {
            $this->store($number, 'Łódź');
        }

        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $other = $this->otherConnection();
        $steps = 0;
        $breaking->beforeEach = function () use ($other, &$steps): void {
            ++$steps;
            $this->store(1 + $steps % 5, 'Żółw ' . $steps, connection: $other);
            $this->store(10 + $steps, 'Gęś', connection: $other);
            $this->delete($other, 'unit', 10 + $steps);
        };

        // WHEN
        $this->changeType(self::definition(true), $breaking);

        // THEN
        $breaking->close();
        $other->close();
        self::assertSame(!$this->isSqlite(), $steps > 4);
        self::assertSame([], $this->notFolded());
        self::assertSame($this->isSqlite() ? [] : range(1, 5), $this->found(\sprintf(self::EVERYWHERE, 'zolw')));
    }

    public function testAColumnThatSomebodyDroppedIsBroughtBack(): void
    {
        // GIVEN
        $this->define('unit', self::fields(true));
        $this->store(1, 'Łódź');
        $this->connection->executeStatement('ALTER TABLE data_unit_v1 DROP COLUMN _folded_name');

        // WHEN
        $this->changeType(self::definition(true));

        // THEN
        self::assertSame([1], $this->found("name contains 'lodz'"));
    }

    /** Most of them are caught up with before anybody has to wait. */
    public function testManyChangesMeanwhileAreCaughtUpWith(): void
    {
        // GIVEN
        $this->define('unit', self::fields(false));
        $words = array_map(static fn(int $number): string => 'Żółw ' . $number, range(0, 300));
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $other = $this->otherConnection();
        $times = 0;
        $breaking->beforeEach = function () use ($other, $words, &$times): void {
            // Each is written once only, and some lists take more than one statement.
            if (++$times <= 30) {
                $this->store($times, 'Żółw', $times % 10 === 0 ? $words : null, $other);
                $other->executeStatement("UPDATE types SET last_change = last_change + 600 WHERE name = 'unit'");
            }
        };

        // WHEN
        $this->changeType(self::definition(true), $breaking);

        // THEN
        $breaking->close();
        $other->close();
        self::assertSame([], $this->notFolded());
        self::assertSame($this->isSqlite() ? [] : range(1, min($times, 30)), $this->found(\sprintf(self::EVERYWHERE, 'zolw')));
    }

    public function testAMigrationFoldsWhatItsStepsMake(): void
    {
        // GIVEN
        $former = self::fields(false);
        $this->define('unit', [...$former, ['name' => 'code', 'kind' => 'integer']], versioned: true);
        $this->store(1, 'Łódź');
        $this->store(2, 'Żółw');
        $this->delete($this->connection, 'unit', 2);
        $fields = self::fields(true);
        $migrator = new Migrator($this->connection);

        // WHEN
        $id = $migrator->start(['name' => 'unit', 'description' => 'A type.', 'versioned' => true, 'fields' => [...array_map(self::described(...), $fields), ['name' => 'title', 'kind' => 'text', 'max_length' => 255, 'searchable' => true, 'classification' => 'public', 'description' => 'A field.']]], [
            ['remove' => ['field' => 'code']],
            ['set' => ['field' => 'title', 'value' => "'Ćma ' ~ old.name"]],
        ]);
        $migrator->run();

        // THEN
        self::assertSame(MigrationState::Switched, $migrator->find('unit', $id)->state);
        self::assertSame([1], $this->found(\sprintf(self::EVERYWHERE, 'lodz') . " and title contains 'cma lodz'"));

        // WHEN
        $this->restore('unit', 2, 1, 'anna', '15:00:00');

        // THEN
        self::assertSame([2], $this->found(\sprintf(self::EVERYWHERE, 'zolw')));
    }

    public function testATypeCanBecomeSearchableAndLongerAtOnce(): void
    {
        // GIVEN
        $text = ['name' => 'a', 'kind' => 'text', 'max_length' => 5];
        $this->define('unit', [['filterable' => true] + $text, ['name' => 'b'] + $text]);
        $this->write($this->connection, 'unit', 1, '{"a":"Łódź","b":"Żółw"}');

        // WHEN
        $this->changeType(self::definitionOf('unit', [['max_length' => 255, 'searchable' => true] + $text, ['name' => 'b', 'max_length' => 255, 'filterable' => true, 'searchable' => true] + $text, ['name' => 'c', 'searchable' => true] + $text]));

        // THEN
        self::assertSame([1], $this->found("a contains 'lodz' and b contains 'zolw' and b == 'Żółw' and not (c contains 'a')"));
        $this->write($this->connection, 'unit', 2, \sprintf('{"a":"%1$s","b":"%1$s","c":"Ł"}', str_repeat('ß', 255)));
        self::assertSame([2], $this->found(\sprintf("a contains '%1\$s' and b contains '%1\$s' and c contains 'l'", str_repeat('s', 255))));
    }

    /** @param list<string>|null $words */
    private function store(int $number, string $text, ?array $words = null, ?Connection $connection = null): void
    {
        $this->write($connection ?? $this->connection, 'unit', $number, json_encode(['name' => $text, 'place' => ['city' => $text], 'words' => [$text, ...\array_slice($words ?? [], 1)], 'parts' => [['note' => $text]]], \JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string, mixed>> */
    private static function fields(bool $searchable): array
    {
        $text = ['kind' => 'text', 'max_length' => 255, 'searchable' => $searchable];
        $inner = $text + ['classification' => 'public', 'description' => 'A field.'];

        return [
            ['name' => 'name'] + $text,
            ['name' => 'place', 'kind' => 'structure', 'fields' => [['name' => 'city'] + $inner]],
            ['name' => 'words', 'kind' => 'list', 'of' => $text],
            ['name' => 'parts', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [['name' => 'note'] + $inner]]],
        ];
    }

    private static function definition(bool $searchable): TypeDefinition
    {
        return self::definitionOf('unit', self::fields($searchable));
    }

    /** @return list<int> */
    private function found(string $filter): array
    {
        $numbers = [];

        foreach ($this->listObjects()(Readers::ofAll('unit'), new TypeName('unit'), new ListParameters('', $filter, '', '', new PageSize(50)))->objects as $object) {
            $numbers[] = (int) substr($object->view->id->value, -12);
        }

        return $numbers;
    }

    private function isSqlite(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
    }
}
