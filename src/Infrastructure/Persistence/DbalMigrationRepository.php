<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\EmptiedFields;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Migrations\Migrations;
use App\Domain\Migrations\MigrationState;
use App\Domain\Migrations\WatchedChanges;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/** @phpstan-type Row array{id: string, name: string, from_major: int|numeric-string, from_minor: int|numeric-string, state: string, total: int|numeric-string|null, copied: int|numeric-string, failed: int|numeric-string, emptied: string, place: string|null, watched: string, obstacle: string|null, has_tables: bool|int, created_at: string, ended_at: string|null, trouble: string|null} */
final readonly class DbalMigrationRepository implements MigrationRepository
{
    private const string SELECT = 'SELECT m.id, t.name, m.from_major, m.from_minor, m.state, m.total, m.copied, m.failed, m.emptied, m.place, m.watched, m.obstacle, m.has_tables, m.created_at, m.ended_at, m.trouble FROM migration_jobs m JOIN types t ON t.id = m.type_id WHERE ';

    private const string DIED = 'The last run ended here without a word, as one does that is killed or needs more memory than it may use.';

    public function __construct(private Connection $connection, private MigrationDocuments $documents) {}

    public function nextId(): MigrationId
    {
        return new MigrationId(Uuid::v7()->toRfc4122());
    }

    public function add(Type $type, Migration $migration, MigrationRequest $request): void
    {
        $this->connection->insert(
            'migration_jobs',
            ['id' => $migration->id->value, 'type_id' => $type->id->value, 'request' => $this->documents->write($request)] + self::row($migration),
            ['has_tables' => Types::BOOLEAN],
        );
    }

    public function find(TypeName $type, MigrationId $id): ?Migration
    {
        /** @var Row|false $row */
        $row = $this->connection->fetchAssociative(self::SELECT . 't.name = ? AND m.id = ?', [$type->value, $id->value]);

        return $row === false ? null : self::read($row);
    }

    public function lock(TypeName $type, MigrationId $id): ?Migration
    {
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // Alone, because the row of the type is not needed.
            $this->connection->fetchOne('SELECT id FROM migration_jobs WHERE id = ? FOR UPDATE', [$id->value]);
        }

        return $this->find($type, $id);
    }

    public function save(Migration $migration): void
    {
        $this->connection->update('migration_jobs', self::row($migration), ['id' => $migration->id->value], ['has_tables' => Types::BOOLEAN]);
    }

    public function requestOf(Migration $migration): MigrationRequest
    {
        $json = $this->connection->fetchOne('SELECT request FROM migration_jobs WHERE id = ?', [$migration->id->value]);

        return \is_string($json) ? $this->documents->parse($json) : throw new \LogicException(\sprintf('There is no migration %s.', $migration->id->value));
    }

    public function ofType(Type $type): Migrations
    {
        /** @var list<Row> $rows */
        $rows = $this->connection->fetchAllAssociative(self::SELECT . 'm.type_id = ? ORDER BY m.id DESC', [$type->id->value]);

        return new Migrations(...array_map(self::read(...), $rows));
    }

    public function begins(Migration $migration): void
    {
        $this->connection->executeStatement('UPDATE migration_jobs SET trouble = CASE WHEN is_begun THEN COALESCE(trouble, ?) ELSE NULL END WHERE id = ?', [self::DIED, $migration->id->value]);
        $this->connection->update('migration_jobs', ['is_begun' => true], ['id' => $migration->id->value], ['is_begun' => Types::BOOLEAN]);
    }

    public function breaksOff(Migration $migration, \Exception $failure): void
    {
        // A message of the database can have values of objects in it.
        $why = $failure instanceof DriverException
            ? \sprintf('The database refused a statement with the error %d (SQLSTATE %s).', $failure->getCode(), $failure->getSQLState() ?? 'unknown')
            : $failure->getMessage();
        $this->connection->update('migration_jobs', ['trouble' => $why, 'is_begun' => true], ['id' => $migration->id->value], ['is_begun' => Types::BOOLEAN]);
    }

    public function goesOn(Migration $migration): void
    {
        $this->connection->update('migration_jobs', ['trouble' => null, 'is_begun' => false], ['id' => $migration->id->value], ['is_begun' => Types::BOOLEAN]);
    }

    public function open(\DateTimeImmutable $now): Migrations
    {
        try {
            /** @var list<Row> $rows */
            $rows = $this->connection->fetchAllAssociative(self::SELECT . 'm.has_tables ORDER BY m.is_begun, m.id');
        } catch (DriverException $exception) {
            // Whoever looks again gets a new connection.
            $this->connection->close();

            throw $exception;
        }

        $open = array_filter(array_map(self::read(...), $rows), static fn(Migration $one): bool => $one->isOpen($now));

        return new Migrations(...array_values($open));
    }

    /** @return array<string, string|int|bool|null> */
    private static function row(Migration $migration): array
    {
        return [
            'from_major' => $migration->from->major->value,
            'from_minor' => $migration->from->minor->value,
            'state' => $migration->state->value,
            'total' => $migration->total,
            'copied' => $migration->copied,
            'failed' => $migration->failed,
            'emptied' => json_encode((object) iterator_to_array($migration->emptied), \JSON_THROW_ON_ERROR),
            'place' => $migration->place?->value,
            'watched' => json_encode((object) array_map(static fn(?ChangeNumber $one): ?int => $one?->value, iterator_to_array($migration->watched)), \JSON_THROW_ON_ERROR),
            'obstacle' => $migration->obstacle,
            'has_tables' => $migration->hasTables,
            'created_at' => FileRow::moment($migration->created),
            'ended_at' => $migration->ended === null ? null : FileRow::moment($migration->ended),
        ];
    }

    /** @param Row $row */
    private static function read(array $row): Migration
    {
        $utc = new \DateTimeZone('UTC');
        $watched = WatchedChanges::none();
        /** @var array<string, int|null> $newest */
        $newest = json_decode($row['watched'], true, flags: \JSON_THROW_ON_ERROR);

        foreach ($newest as $type => $number) {
            $watched = $watched->with(new TypeName($type), $number === null ? null : new ChangeNumber($number));
        }

        $emptied = EmptiedFields::none();
        /** @var array<string, int> $objects */
        $objects = json_decode($row['emptied'], true, flags: \JSON_THROW_ON_ERROR);

        foreach ($objects as $path => $count) {
            $emptied = $emptied->plus(new FieldPath($path), $count);
        }

        return new Migration(
            new MigrationId($row['id']),
            new TypeName($row['name']),
            new TypeVersion(new MajorVersion((int) $row['from_major']), new MinorVersion((int) $row['from_minor'])),
            new \DateTimeImmutable($row['created_at'], $utc),
            MigrationState::from($row['state']),
            $row['total'] === null ? null : (int) $row['total'],
            (int) $row['copied'],
            (int) $row['failed'],
            $emptied,
            $row['place'] === null ? null : new ObjectId($row['place']),
            $watched,
            $row['obstacle'],
            $row['ended_at'] === null ? null : new \DateTimeImmutable($row['ended_at'], $utc),
            (bool) $row['has_tables'],
            $row['trouble'],
        );
    }
}
