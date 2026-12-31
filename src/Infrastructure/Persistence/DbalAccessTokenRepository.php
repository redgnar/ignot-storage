<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Access\AccessGrant;
use App\Domain\Access\AccessToken;
use App\Domain\Access\AccessTokenHash;
use App\Domain\Access\AccessTokenRepository;
use App\Domain\Access\FileScope;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

final readonly class DbalAccessTokenRepository implements AccessTokenRepository
{
    public function __construct(private Connection $connection) {}

    public function add(AccessToken $token): void
    {
        $this->connection->insert('access_tokens', [
            'hash' => $token->hash->value,
            'profile' => $token->grant->profile->value,
            'given' => self::write($token->grant->values),
            'actor' => $token->grant->actor->value,
            'only_type' => $token->grant->only?->type->value,
            'only_id' => $token->grant->only?->object->value,
            'only_file' => $token->grant->only?->file->value,
            'ends_at' => $token->endsAt->setTimezone(new \DateTimeZone('UTC')),
        ], ['ends_at' => Types::DATETIME_IMMUTABLE]);
    }

    public function find(AccessTokenHash $hash): ?AccessToken
    {
        /** @var array{profile: string, given: string, actor: string, only_type: string|null, only_id: string|null, only_file: string|null, ends_at: string}|false $row */
        $row = $this->connection->fetchAssociative('SELECT profile, given, actor, only_type, only_id, only_file, ends_at FROM access_tokens WHERE hash = ?', [$hash->value]);

        if ($row === false) {
            return null;
        }

        return new AccessToken(
            $hash,
            new AccessGrant(
                new ProfileName($row['profile']),
                self::read($row['given']),
                new CallerIdentity($row['actor']),
                isset($row['only_type'], $row['only_id'], $row['only_file'])
                    ? new FileScope(new TypeName($row['only_type']), new ObjectId($row['only_id']), new FieldPath($row['only_file']))
                    : null,
            ),
            new \DateTimeImmutable($row['ends_at'], new \DateTimeZone('UTC')),
        );
    }

    public function remove(AccessTokenHash $hash): void
    {
        $this->connection->delete('access_tokens', ['hash' => $hash->value]);
    }

    public function removeEnded(\DateTimeImmutable $now): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM access_tokens WHERE ends_at <= ?',
            [$now->setTimezone(new \DateTimeZone('UTC'))],
            [Types::DATETIME_IMMUTABLE],
        );
    }

    private static function write(GivenValues $values): string
    {
        $written = [];

        foreach ($values as $value) {
            $written[$value->parameter->value] = $value->value;
        }

        return json_encode((object) $written, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function read(string $json): GivenValues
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
