<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Access\AccessToken;
use App\Domain\Access\AccessTokenHash;
use App\Domain\Access\AccessTokenRepository;
use App\Domain\Access\GivenValues;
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
}
