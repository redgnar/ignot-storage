<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\RevisionNumber;

/** What the registry of a type keeps about one object, whatever its content. */
final readonly class RegistryRow
{
    public const array COLUMNS = ['rev', 'created_at', 'created_by', 'updated_at', 'updated_by'];

    public function __construct(
        public RevisionNumber $revision,
        public Authorship $created,
        public Authorship $changed,
    ) {}

    /** @param array{rev: int|numeric-string, created_at: string, created_by: string, updated_at: string, updated_by: string} $row */
    public static function read(array $row): self
    {
        return new self(
            new RevisionNumber((int) $row['rev']),
            self::authorship($row['created_by'], $row['created_at']),
            self::authorship($row['updated_by'], $row['updated_at']),
        );
    }

    /** @return array<string, string|int|bool> */
    public static function write(DataObject $object): array
    {
        return [
            'rev' => $object->revision->value,
            'created_at' => self::moment($object->created),
            'created_by' => $object->created->by->value,
            'updated_at' => self::moment($object->changed),
            'updated_by' => $object->changed->by->value,
            'deleted' => $object->content === null,
            'erased' => $object->erased,
        ];
    }

    public static function moment(Authorship $authorship): string
    {
        return $authorship->at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function authorship(string $by, string $at): Authorship
    {
        return new Authorship(new CallerIdentity($by), new \DateTimeImmutable($at, new \DateTimeZone('UTC')));
    }
}
