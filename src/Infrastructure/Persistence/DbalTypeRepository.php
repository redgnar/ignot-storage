<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\LocatedField;
use App\Domain\Migrations\MigrationId;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\Change\FieldBeginnings;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeHistory;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeState;
use App\Domain\Types\TypeVersion;
use App\Domain\Types\VersionBeginning;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

final class DbalTypeRepository implements TypeRepository
{
    private const int MAX_PARSED = 64;

    /** @var array<string, TypeDefinition> by the text, so that a changed one is never taken for the former */
    private array $parsed = [];

    public function __construct(private readonly Connection $connection, private readonly TypeDefinitionParser $parser) {}

    public function nextId(): TypeId
    {
        return new TypeId(Uuid::v7()->toRfc4122());
    }

    public function find(TypeName $name): ?Type
    {
        /** @var array{id: string, created_at: string, versioned_at: string, major: int|numeric-string, minor: int|numeric-string, definition: string, state: string, migration_id: string|null, had_files: bool|int, beginnings: string|null}|false $row */
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT t.id, t.created_at, t.migration_id, t.had_files, v.created_at AS versioned_at, v.major, v.minor, v.definition, v.state, v.beginnings
                FROM types t JOIN type_versions v ON v.type_id = t.id AND (t.active_major IS NULL OR (v.major = t.active_major AND v.minor = t.active_minor))
                WHERE t.name = ?
                SQL,
            [$name->value],
        );

        if ($row === false) {
            return null;
        }

        return new Type(
            new TypeId($row['id']),
            $this->definition($name, $row['definition']),
            new TypeVersion(new MajorVersion((int) $row['major']), new MinorVersion((int) $row['minor'])),
            TypeState::from($row['state']),
            new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC')),
            new \DateTimeImmutable($row['versioned_at'], new \DateTimeZone('UTC')),
            $row['migration_id'] === null ? null : new MigrationId($row['migration_id']),
            (bool) $row['had_files'],
            beginnings: self::beginnings($row['beginnings']),
        );
    }

    public function definitionIn(Type $type, TypeVersion $version): TypeDefinition
    {
        if ($version->equals($type->version)) {
            return $type->definition;
        }

        $json = $this->connection->fetchOne('SELECT definition FROM type_versions WHERE type_id = ? AND major = ? AND minor = ?', [$type->id->value, $version->major->value, $version->minor->value]);

        return \is_string($json)
            ? $this->definition($type->definition->name, $json)
            : throw new \LogicException(\sprintf('The type "%s" never had a version %s.', $type->definition->name->value, $version->toString()));
    }

    public function history(Type $type): TypeHistory
    {
        /** @var non-empty-list<array{major: int|numeric-string, minor: int|numeric-string, changes_before: int|numeric-string, became: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT major, minor, changes_before, became FROM type_versions WHERE type_id = ? ORDER BY major, minor', [$type->id->value]);

        return new TypeHistory(...array_map(static fn(array $row): VersionBeginning => new VersionBeginning(
            new TypeVersion(new MajorVersion((int) $row['major']), new MinorVersion((int) $row['minor'])),
            (int) $row['changes_before'] === 0 ? null : new ChangeNumber((int) $row['changes_before']),
            self::succession($row['became']),
        ), $rows));
    }

    public function save(Type $type): void
    {
        // By default MariaDB refuses to point at a type whose row changed after the transaction first read anything,
        // which every write to its objects does.
        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform && !$this->connection->isTransactionActive()) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        $this->connection->transactional(function () use ($type): void {
            $row = [
                'description' => $type->definition->description->value,
                'search_text' => SearchText::of($type->definition->name->value, $type->definition->description->value),
                'active_major' => $type->isActive() ? $type->version->major->value : null,
                'active_minor' => $type->isActive() ? $type->version->minor->value : null,
                'migration_id' => $type->migration?->value,
                'had_files' => $type->hadFiles,
            ];

            if ($this->connection->fetchOne('SELECT 1 FROM types WHERE id = ?', [$type->id->value]) === false) {
                $this->connection->insert('types', ['id' => $type->id->value, 'name' => $type->definition->name->value, 'created_at' => self::utc($type->createdAt)] + $row, ['created_at' => Types::DATETIME_IMMUTABLE, 'had_files' => Types::BOOLEAN]);
                $this->saveVersion($type);
            } else {
                // In the order of whoever writes objects, who would be in the way otherwise.
                $this->saveVersion($type);
                $this->connection->update('types', $row, ['id' => $type->id->value], ['had_files' => Types::BOOLEAN]);
            }

            $this->saveReferences($type);
        });
    }

    private function saveVersion(Type $type): void
    {
        $key = ['type_id' => $type->id->value, 'major' => $type->version->major->value, 'minor' => $type->version->minor->value];
        $row = ['definition' => $this->parser->write($type->definition), 'state' => $type->state->value];

        if ($this->connection->fetchOne('SELECT 1 FROM type_versions WHERE type_id = ? AND major = ? AND minor = ?', array_values($key)) !== false) {
            $this->connection->update('type_versions', $row, $key);

            return;
        }

        $became = array_map(static fn(?FieldPath $place): ?string => $place?->value, iterator_to_array($type->became));
        $beginnings = array_map(static fn(MajorVersion $major): int => $major->value, iterator_to_array($type->beginnings));
        $this->connection->update('type_versions', ['state' => TypeState::Former->value], ['type_id' => $type->id->value, 'state' => TypeState::Active->value]);
        $this->connection->insert('type_versions', $key + $row + [
            'created_at' => self::utc($type->versionCreatedAt),
            // Nobody writes an object until this version is there.
            'changes_before' => $this->connection->fetchOne('SELECT last_change FROM types WHERE id = ?', [$type->id->value]),
            'became' => $became === [] ? null : json_encode($became, \JSON_THROW_ON_ERROR),
            'beginnings' => $beginnings === [] ? null : json_encode($beginnings, \JSON_THROW_ON_ERROR),
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);
    }

    private function saveReferences(Type $type): void
    {
        /** @var array<string, string> $present */
        $present = $this->connection->fetchAllKeyValue('SELECT r.field, t.name FROM type_references r JOIN types t ON t.id = r.target_id WHERE r.type_id = ?', [$type->id->value]);
        $targets = [];

        foreach (LocatedField::all($type->definition->fields) as $located) {
            if ($located->field instanceof ReferenceField) {
                $targets[$located->path()] = $located->field->to->value;
            }
        }

        foreach (array_keys(array_diff_assoc($present, $targets)) as $field) {
            $this->connection->delete('type_references', ['type_id' => $type->id->value, 'field' => $field]);
        }

        // MariaDB locks the rows of the targets, and whoever takes several of them does it by name.
        asort($targets, \SORT_STRING);

        foreach (array_diff_assoc($targets, $present) as $field => $target) {
            $this->connection->insert('type_references', [
                'type_id' => $type->id->value,
                'field' => $field,
                // Within the INSERT, MariaDB would lock the row.
                'target_id' => $this->connection->fetchOne('SELECT id FROM types WHERE name = ?', [$target]),
            ]);
        }
    }

    private static function beginnings(?string $json): FieldBeginnings
    {
        /** @var array<string, int> $majors */
        $majors = $json === null ? [] : json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return new FieldBeginnings(array_map(static fn(int $major): MajorVersion => new MajorVersion($major), $majors));
    }

    private static function succession(?string $json): FieldSuccession
    {
        /** @var array<string, string|null> $places */
        $places = $json === null ? [] : json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return new FieldSuccession(array_map(static fn(?string $place): ?FieldPath => $place === null ? null : new FieldPath($place), $places));
    }

    private static function utc(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'));
    }

    private function definition(TypeName $name, string $json): TypeDefinition
    {
        if (isset($this->parsed[$json])) {
            return $this->parsed[$json];
        }

        if (\count($this->parsed) >= self::MAX_PARSED) {
            unset($this->parsed[array_key_first($this->parsed)]);
        }

        try {
            return $this->parsed[$json] = $this->parser->parse($json);
        } catch (DefinitionNotValid $exception) {
            throw new \LogicException(\sprintf('The stored definition of the type "%s" is not valid.', $name->value), previous: $exception);
        }
    }
}
