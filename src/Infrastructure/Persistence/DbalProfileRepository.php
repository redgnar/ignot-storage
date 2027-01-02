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
use App\Domain\Access\ReplacedProfile;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Objects\Signature;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;

final readonly class DbalProfileRepository implements ProfileRepository
{
    public function __construct(private Connection $connection, private AccessDocuments $documents) {}

    public function find(ProfileName $name): ?Profile
    {
        return $this->read($name, '');
    }

    public function withRuleFor(TypeName $type): Profiles
    {
        /** @var list<array{name: string, document: string, checked: string|null, revision: int|string}> $stored */
        $stored = $this->connection->fetchAllAssociative('SELECT name, document, checked, revision FROM profiles ORDER BY name');
        $found = [];

        foreach ($stored as ['name' => $name, 'document' => $document, 'checked' => $checked, 'revision' => $revision]) {
            try {
                $profile = $this->documents->profile($document)->named(new ProfileName($name), self::versions($checked), new RevisionNumber((int) $revision));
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

    public function replaced(ProfileName $name): ?ReplacedProfile
    {
        /** @var array{document: string, checked: string|null, revision: int|string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT document, checked, revision FROM profiles WHERE name = ?' . ($this->connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE'),
            [$name->value],
        );

        if ($row === false) {
            return null;
        }

        $revision = new RevisionNumber((int) $row['revision']);

        try {
            return new ReplacedProfile($revision, $this->documents->profile($row['document'])->named($name, self::versions($row['checked']), $revision));
        } catch (ProfileNotValid) {
            return new ReplacedProfile($revision, null);
        }
    }

    public function add(Profile $profile, Signature $signature): void
    {
        $this->connection->insert('profiles', ['name' => $profile->name->value] + $this->row($profile, $signature), ['changed_at' => Types::DATETIME_IMMUTABLE]);
    }

    public function save(Profile $profile, Signature $signature): void
    {
        $this->connection->update('profiles', $this->row($profile, $signature), ['name' => $profile->name->value], ['changed_at' => Types::DATETIME_IMMUTABLE]);
    }

    public function remove(ProfileName $name): bool
    {
        // The foreign key of the tokens takes them with it.
        return $this->connection->delete('profiles', ['name' => $name->value]) > 0;
    }

    /** @return array<string, string|int|\DateTimeImmutable|null> */
    private function row(Profile $profile, Signature $signature): array
    {
        $checked = [];

        foreach ($profile->types as $rule) {
            $checked[$rule->type->value] = $rule->checked->value;
        }

        return ['description' => $profile->description->value, 'document' => $this->documents->write($profile), 'checked' => json_encode($checked, \JSON_THROW_ON_ERROR), 'revision' => $profile->revision->value, 'changed_by' => $signature->by?->value, 'changed_at' => $signature->at->setTimezone(new \DateTimeZone('UTC'))];
    }

    private function read(ProfileName $name, string $lock): ?Profile
    {
        /** @var array{document: string, checked: string|null, revision: int|string}|false $row */
        $row = $this->connection->fetchAssociative('SELECT document, checked, revision FROM profiles WHERE name = ?' . $lock, [$name->value]);

        return $row === false ? null : self::stored($this->documents, $name, $row['document'], $row['checked'], new RevisionNumber((int) $row['revision']));
    }

    public static function stored(AccessDocuments $documents, ProfileName $name, string $document, ?string $checked, RevisionNumber $revision): Profile
    {
        try {
            return $documents->profile($document)->named($name, self::versions($checked), $revision);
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
