<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Issuer\Exception\IssuerNotValid;
use App\Domain\Access\Issuer\Issuer;
use App\Domain\Access\Issuer\IssuerIdentifier;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Issuer\IssuerRepository;
use App\Domain\Access\Issuer\ReplacedIssuer;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;

/** @phpstan-type IssuerRow array{document: string, revision: int|string, changed_at: string, changed_by: string} */
final readonly class DbalIssuerRepository implements IssuerRepository
{
    private const array TYPES = ['changed_at' => Types::DATETIME_IMMUTABLE];

    public function __construct(private Connection $connection, private AccessDocuments $documents) {}

    public function find(IssuerName $name): ?Issuer
    {
        $row = $this->row($name, '');

        return $row === null ? null : self::stored($this->documents, $name, $row);
    }

    public function replaced(IssuerName $name): ?ReplacedIssuer
    {
        $row = $this->row($name, $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE');

        if ($row === null) {
            return null;
        }

        try {
            return new ReplacedIssuer(new RevisionNumber((int) $row['revision']), self::read($this->documents, $name, $row));
        } catch (IssuerNotValid) {
            return new ReplacedIssuer(new RevisionNumber((int) $row['revision']), null);
        }
    }

    public function calledSo(IssuerIdentifier $identifier): ?IssuerName
    {
        $name = $this->connection->fetchOne('SELECT name FROM issuers WHERE identifier = ?', [$identifier->value]);

        return \is_string($name) ? new IssuerName($name) : null;
    }

    public function add(Issuer $issuer): void
    {
        $this->connection->insert('issuers', ['name' => $issuer->name->value] + $this->columns($issuer), self::TYPES);
        $this->give($issuer);
    }

    public function save(Issuer $issuer): void
    {
        $this->connection->update('issuers', $this->columns($issuer), ['name' => $issuer->name->value], self::TYPES);
        $this->connection->delete('issuer_profiles', ['issuer' => $issuer->name->value]);
        $this->give($issuer);
    }

    public function remove(IssuerName $name): void
    {
        $this->connection->delete('issuers', ['name' => $name->value]);
    }

    /** @param IssuerRow $row */
    public static function stored(AccessDocuments $documents, IssuerName $name, array $row): Issuer
    {
        try {
            return self::read($documents, $name, $row);
        } catch (IssuerNotValid $exception) {
            throw new \LogicException(\sprintf('The stored issuer "%s" is not valid.', $name->value), previous: $exception);
        }
    }

    /**
     * @param IssuerRow $row
     *
     * @throws IssuerNotValid
     */
    private static function read(AccessDocuments $documents, IssuerName $name, array $row): Issuer
    {
        $changed = new Authorship(new CallerIdentity($row['changed_by']), new \DateTimeImmutable($row['changed_at'], new \DateTimeZone('UTC')));

        return $documents->issuer($row['document'])->named($name, new RevisionNumber((int) $row['revision']), $changed);
    }

    /** @return array<string, mixed> */
    private function columns(Issuer $issuer): array
    {
        return [
            'identifier' => $issuer->identifier->value,
            'document' => $this->documents->writeIssuer($issuer),
            'revision' => $issuer->revision->value,
            'changed_at' => $issuer->changed->at->setTimezone(new \DateTimeZone('UTC')),
            'changed_by' => $issuer->changed->by->value,
        ];
    }

    private function give(Issuer $issuer): void
    {
        foreach ($issuer->profiles as $profile) {
            $this->connection->insert('issuer_profiles', ['issuer' => $issuer->name->value, 'profile' => $profile->value]);
        }
    }

    /** @return IssuerRow|null */
    private function row(IssuerName $name, string $lock): ?array
    {
        /** @var IssuerRow|false $row */
        $row = $this->connection->fetchAssociative('SELECT document, revision, changed_at, changed_by FROM issuers WHERE name = ?' . $lock, [$name->value]);

        return $row === false ? null : $row;
    }
}
