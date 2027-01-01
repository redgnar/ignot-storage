<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Access\CheckedVersions;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Access\Profiles;
use App\Domain\Types\MajorVersion;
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
        /** @var list<array{name: string, document: string, checked: string|null}> $stored */
        $stored = $this->connection->fetchAllAssociative('SELECT name, document, checked FROM profiles ORDER BY name');
        $found = [];

        foreach ($stored as ['name' => $name, 'document' => $document, 'checked' => $checked]) {
            try {
                $profile = $this->documents->profile($document)->named(new ProfileName($name), self::versions($checked));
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
        $checked = [];

        foreach ($profile->types as $rule) {
            $checked[$rule->type->value] = $rule->checked->value;
        }

        $row = ['description' => $profile->description->value, 'document' => $this->documents->write($profile), 'checked' => json_encode($checked, \JSON_THROW_ON_ERROR)];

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
        /** @var array{document: string, checked: string|null}|false $row */
        $row = $this->connection->fetchAssociative('SELECT document, checked FROM profiles WHERE name = ?' . $lock, [$name->value]);

        return $row === false ? null : self::stored($this->documents, $name, $row['document'], $row['checked']);
    }

    public static function stored(AccessDocuments $documents, ProfileName $name, string $document, ?string $checked): Profile
    {
        try {
            return $documents->profile($document)->named($name, self::versions($checked));
        } catch (ProfileNotValid $exception) {
            throw new \LogicException(\sprintf('The stored profile "%s" is not valid.', $name->value), previous: $exception);
        }
    }

    private static function versions(?string $json): CheckedVersions
    {
        /** @var array<string, int> $majors */
        $majors = $json === null ? [] : json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return new CheckedVersions(array_map(static fn(int $major): MajorVersion => new MajorVersion($major), $majors));
    }
}
