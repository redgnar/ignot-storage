<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\LocatedField;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeState;
use App\Domain\Types\TypeVersion;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

final readonly class DbalTypeRepository implements TypeRepository
{
    public function __construct(private Connection $connection, private TypeDefinitionParser $parser) {}

    public function nextId(): TypeId
    {
        return new TypeId(Uuid::v7()->toRfc4122());
    }

    public function find(TypeName $name): ?Type
    {
        /** @var array{id: string, created_at: string, major: int|numeric-string, minor: int|numeric-string, definition: string, state: string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT t.id, t.created_at, v.major, v.minor, v.definition, v.state FROM types t JOIN type_versions v ON v.type_id = t.id WHERE t.name = ?',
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
        );
    }

    public function save(Type $type): void
    {
        // By default MariaDB refuses to point at a type whose row changed after the transaction first read anything,
        // which every write to its objects does.
        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        $this->connection->transactional(function () use ($type): void {
            $version = ['type_id' => $type->id->value, 'major' => $type->version->major->value, 'minor' => $type->version->minor->value];
            $typeRow = [
                'description' => $type->definition->description->value,
                'search_text' => SearchText::of($type->definition->name->value, $type->definition->description->value),
                'active_major' => $type->isActive() ? $type->version->major->value : null,
                'active_minor' => $type->isActive() ? $type->version->minor->value : null,
            ];
            $versionRow = ['definition' => $this->parser->write($type->definition), 'state' => $type->state->value];

            if ($this->connection->fetchOne('SELECT 1 FROM types WHERE id = ?', [$type->id->value]) !== false) {
                $this->connection->update('types', $typeRow, ['id' => $type->id->value]);
                $this->connection->update('type_versions', $versionRow, $version);
                $this->saveReferences($type);

                return;
            }

            $created = ['created_at' => $type->createdAt->setTimezone(new \DateTimeZone('UTC'))];
            $format = ['created_at' => Types::DATETIME_IMMUTABLE];
            $this->connection->insert('types', ['id' => $type->id->value, 'name' => $type->definition->name->value] + $typeRow + $created, $format);
            $this->connection->insert('type_versions', $version + $versionRow + $created, $format);
            $this->saveReferences($type);
        });
    }

    private function saveReferences(Type $type): void
    {
        $this->connection->delete('type_references', ['type_id' => $type->id->value]);

        $targets = [];

        foreach (LocatedField::all($type->definition->fields) as $located) {
            if ($located->field instanceof ReferenceField) {
                $targets[$located->path()] = $located->field->to->value;
            }
        }

        // MariaDB locks the rows of the targets, and whoever takes several of them does it by name.
        asort($targets, \SORT_STRING);

        foreach ($targets as $field => $target) {
            $this->connection->insert('type_references', [
                'type_id' => $type->id->value,
                'field' => $field,
                // Within the INSERT, MariaDB would lock the row.
                'target_id' => $this->connection->fetchOne('SELECT id FROM types WHERE name = ?', [$target]),
            ]);
        }
    }

    private function definition(TypeName $name, string $json): TypeDefinition
    {
        try {
            return $this->parser->parse($json);
        } catch (DefinitionNotValid $exception) {
            throw new \LogicException(\sprintf('The stored definition of the type "%s" is not valid.', $name->value), previous: $exception);
        }
    }
}
