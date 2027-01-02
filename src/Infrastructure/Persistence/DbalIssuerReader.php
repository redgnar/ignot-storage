<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\Issuer\OpenedIssuer;
use App\Application\Access\Issuer\Port\IssuerReader;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Issuer\IssuerIdentifier;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use Doctrine\DBAL\Connection;

final readonly class DbalIssuerReader implements IssuerReader
{
    private const array NOBODY = [
        'document' => '{"description":"-","issuer":"-","audience":"-","keys":[{"id":"-","algorithm":"ES256","public_key":"-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----"}],"profiles":["nobody"],"values":{"nobody":{"claim":"-"}},"actor_claim":"-"}',
        'revision' => 1,
        'changed_at' => '2027-01-02 00:00:00',
        'changed_by' => '-',
    ];

    public function __construct(private Connection $connection, private AccessDocuments $documents) {}

    public function find(IssuerIdentifier $identifier): ?OpenedIssuer
    {
        /** @var list<array{name: string, document: string, revision: int|string, changed_at: string, changed_by: string, profile: string|null, rules: string|null, checked: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT i.name, i.document, i.revision, i.changed_at, i.changed_by, p.name AS profile, p.document AS rules, p.checked FROM issuers i LEFT JOIN issuer_profiles g ON g.issuer = i.name LEFT JOIN profiles p ON p.name = g.profile WHERE i.identifier = ?',
            [$identifier->value],
        );

        if ($rows === []) {
            // It takes as long as one that is there, or whoever tries names learns which are registered.
            DbalIssuerRepository::stored($this->documents, new IssuerName('nobody'), self::NOBODY);

            return null;
        }

        return new OpenedIssuer(
            DbalIssuerRepository::stored($this->documents, new IssuerName($rows[0]['name']), $rows[0]),
            function (ProfileName $name) use ($rows): ?Profile {
                $row = array_find($rows, static fn(array $row): bool => $row['profile'] === $name->value);

                return $row === null || $row['rules'] === null ? null : DbalProfileRepository::stored($this->documents, $name, $row['rules'], $row['checked']);
            },
        );
    }
}
