<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\OpenedAccess;
use App\Application\Access\Port\AccessReader;
use App\Domain\Access\AccessGrant;
use App\Domain\Access\AccessToken;
use App\Domain\Access\AccessTokenHash;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\FileScope;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;

/** @phpstan-type Row array{profile: string, given: string, actor: string, only_type: string|null, only_id: string|null, only_file: string|null, ends_at: string, document: string, checked: string|null, revision: int|string} */
final readonly class DbalAccessReader implements AccessReader
{
    public function __construct(private Connection $connection, private AccessDocuments $documents) {}

    public function find(AccessTokenHash $hash): ?OpenedAccess
    {
        /** @var Row|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT t.profile, t.given, t.actor, t.only_type, t.only_id, t.only_file, t.ends_at, p.document, p.checked, p.revision FROM access_tokens t JOIN profiles p ON p.name = t.profile WHERE t.hash = ?',
            [$hash->value],
        );

        if ($row === false) {
            return null;
        }

        $profile = new ProfileName($row['profile']);
        $grant = new AccessGrant($profile, self::values($row['given']), new CallerIdentity($row['actor']), self::only($row));

        return new OpenedAccess(
            new AccessToken($hash, $grant, new \DateTimeImmutable($row['ends_at'], new \DateTimeZone('UTC'))),
            DbalProfileRepository::stored($this->documents, $profile, $row['document'], $row['checked'], new RevisionNumber((int) $row['revision'])),
        );
    }

    /** @param Row $row */
    private static function only(array $row): ?FileScope
    {
        return match (true) {
            isset($row['only_type'], $row['only_id'], $row['only_file']) => new FileScope(new TypeName($row['only_type']), new ObjectId($row['only_id']), new FieldPath($row['only_file'])),
            !isset($row['only_type']) && !isset($row['only_id']) && !isset($row['only_file']) => null,
            // Without its scope it would open everything the profile shows.
            default => throw new \LogicException('A stored access token names a part of a file scope only.'),
        };
    }

    private static function values(string $json): GivenValues
    {
        /** @var array<string, string|int|float|bool> $values */
        $values = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return new GivenValues(...array_map(
            static fn(string $name, string|int|float|bool $value): GivenValue => new GivenValue(new ParameterName($name), $value),
            array_keys($values),
            $values,
        ));
    }
}
