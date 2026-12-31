<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Access\Profiles;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalProfileRepository implements ProfileRepository
{
    public function __construct(private Connection $connection, private AccessDocuments $documents) {}

    public function find(ProfileName $name): ?Profile
    {
        return $this->read($name, '');
    }

    public function withRuleFor(TypeName $type): Profiles
    {
        /** @var array<string, string> $stored */
        $stored = $this->connection->fetchAllKeyValue('SELECT name, document FROM profiles ORDER BY name');
        $found = [];

        foreach ($stored as $name => $document) {
            try {
                $profile = $this->documents->profile($document)->named(new ProfileName($name));
            } catch (ProfileNotValid) {
                continue;
            }

            if ($profile->types->of($type) !== null) {
                $found[] = $profile;
            }
        }

        return new Profiles(...$found);
    }

    public function hold(ProfileName $name): ?Profile
    {
        $platform = $this->connection->getDatabasePlatform();

        return $this->read($name, match (true) {
            $platform instanceof PostgreSQLPlatform => ' FOR SHARE',
            $platform instanceof SQLitePlatform => '',
            default => ' LOCK IN SHARE MODE',
        });
    }

    public function save(Profile $profile): bool
    {
        $name = ['name' => $profile->name->value];
        $row = ['description' => $profile->description->value, 'document' => $this->documents->write($profile)];

        if ($this->connection->fetchOne('SELECT 1 FROM profiles WHERE name = ?', [$profile->name->value]) === false) {
            $this->connection->insert('profiles', $name + $row);

            return true;
        }

        $this->connection->update('profiles', $row, $name);

        return false;
    }

    public function remove(ProfileName $name): bool
    {
        // The foreign key of the tokens takes them with it.
        return $this->connection->delete('profiles', ['name' => $name->value]) > 0;
    }

    private function read(ProfileName $name, string $lock): ?Profile
    {
        /** @var string|false $document */
        $document = $this->connection->fetchOne('SELECT document FROM profiles WHERE name = ?' . $lock, [$name->value]);

        return $document === false ? null : self::stored($this->documents, $name, $document);
    }

    public static function stored(AccessDocuments $documents, ProfileName $name, string $document): Profile
    {
        try {
            return $documents->profile($document)->named($name);
        } catch (ProfileNotValid $exception) {
            throw new \LogicException(\sprintf('The stored profile "%s" is not valid.', $name->value), previous: $exception);
        }
    }
}
