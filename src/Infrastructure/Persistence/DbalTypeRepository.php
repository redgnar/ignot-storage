<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeState;
use App\Domain\Types\Version;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

final readonly class DbalTypeRepository implements TypeRepository
{
    public function __construct(private Connection $connection, private TypeDefinitionParser $parser) {}

    public function nextId(): string
    {
        return Uuid::v7()->toRfc4122();
    }

    public function find(string $name): ?Type
    {
        /** @var array{id: string, created_at: string, major: int|numeric-string, minor: int|numeric-string, definition: string, state: string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT t.id, t.created_at, v.major, v.minor, v.definition, v.state FROM types t JOIN type_versions v ON v.type_id = t.id WHERE t.name = ?',
            [$name],
        );

        if ($row === false) {
            return null;
        }

        return new Type(
            $row['id'],
            $this->definition($name, $row['definition']),
            new Version((int) $row['major'], (int) $row['minor']),
            TypeState::from($row['state']),
            new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC')),
        );
    }

    public function save(Type $type): void
    {
        $this->connection->transactional(function () use ($type): void {
            $version = ['type_id' => $type->id, 'major' => $type->version->major, 'minor' => $type->version->minor];
            $typeRow = [
                'description' => $type->definition->description,
                'search_text' => SearchText::of($type->definition->name, $type->definition->description),
                'active_major' => $type->isActive() ? $type->version->major : null,
                'active_minor' => $type->isActive() ? $type->version->minor : null,
            ];
            $versionRow = ['definition' => $this->parser->write($type->definition), 'state' => $type->state->value];

            if ($this->connection->fetchOne('SELECT 1 FROM types WHERE id = ?', [$type->id]) !== false) {
                $this->connection->update('types', $typeRow, ['id' => $type->id]);
                $this->connection->update('type_versions', $versionRow, $version);

                return;
            }

            $created = ['created_at' => $type->createdAt->setTimezone(new \DateTimeZone('UTC'))];
            $format = ['created_at' => Types::DATETIME_IMMUTABLE];
            $this->connection->insert('types', ['id' => $type->id, 'name' => $type->definition->name] + $typeRow + $created, $format);
            $this->connection->insert('type_versions', $version + $versionRow + $created, $format);
        });
    }

    private function definition(string $name, string $json): TypeDefinition
    {
        try {
            return $this->parser->parse($json);
        } catch (DefinitionNotValid $exception) {
            throw new \LogicException(\sprintf('The stored definition of the type "%s" is not valid.', $name), previous: $exception);
        }
    }
}
