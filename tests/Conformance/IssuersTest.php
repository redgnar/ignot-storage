<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Issuer\Issuer;
use App\Domain\Access\Issuer\IssuerIdentifier;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use App\Infrastructure\Persistence\DbalIssuerReader;
use App\Infrastructure\Persistence\DbalIssuerRepository;
use App\Infrastructure\Persistence\DbalProfileRepository;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use App\Tests\StoredAccess;
use App\Tests\TokenSigner;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class IssuersTest extends ConformanceTestCase
{
    private const string KEY = "-----BEGIN PUBLIC KEY-----\nTESTKEY=\n-----END PUBLIC KEY-----\n";

    public function testAnIssuerIsReadAsItWasSaved(): void
    {
        // GIVEN
        $issuers = $this->issuers();
        $first = self::issuer('north', profiles: ['a', 'b']);
        $second = self::issuer('north', 'Żółć 🙂', 'https://login.north.example/A', ['b', 'c'], 2);

        // WHEN
        $issuers->add($first);
        $found = $issuers->find($first->name);
        $issuers->save($second);

        // THEN
        self::assertEquals($first, $found);
        self::assertEquals($second, $issuers->find($first->name));
        self::assertEquals($second, $issuers->replaced($first->name)?->issuer);
        self::assertSame(['b', 'c'], $this->connection->fetchFirstColumn('SELECT profile FROM issuer_profiles ORDER BY profile'));
        self::assertSame('north', $issuers->calledSo(new IssuerIdentifier('https://login.north.example/A'))?->value);
        self::assertNull($issuers->calledSo(new IssuerIdentifier('https://login.north.example/a')));
    }

    public function testADeletedIssuerLeavesNothing(): void
    {
        // GIVEN
        $issuers = $this->issuers();
        $issuers->add(self::issuer('north'));
        $issuers->add(self::issuer('south', identifier: 'south'));

        // WHEN
        $issuers->remove(new IssuerName('north'));

        // THEN
        self::assertNull($issuers->find(new IssuerName('north')));
        self::assertNull($issuers->replaced(new IssuerName('north')));
        self::assertSame(['south'], $this->connection->fetchFirstColumn('SELECT issuer FROM issuer_profiles'));
    }

    public function testTwoIssuersCannotBeCalledTheSame(): void
    {
        // GIVEN
        $this->issuers()->add(self::issuer('north'));

        // THEN
        $this->expectException(UniqueConstraintViolationException::class);

        // WHEN
        $this->issuers()->add(self::issuer('south'));
    }

    public function testAnIssuerThatCanNoLongerBeReadOpensNothingAndCanBeReplaced(): void
    {
        // GIVEN
        $issuers = $this->issuers();
        $issuers->add(self::issuer('north'));
        $this->connection->update('issuers', ['document' => '{}', 'revision' => 4], ['name' => 'north']);

        // WHEN
        $replaced = $issuers->replaced(new IssuerName('north'));

        // THEN
        self::assertSame([4, null], [$replaced?->revision->value, $replaced?->issuer]);
        $issuers->save(self::issuer('north', revision: 5));
        self::assertSame(5, $issuers->find(new IssuerName('north'))?->revision->value);
        $this->connection->update('issuers', ['document' => '{}'], ['name' => 'north']);
        $this->expectException(\LogicException::class);
        $issuers->find(new IssuerName('north'));
    }

    public function testAnIssuerAndItsProfilesTakeOneQuery(): void
    {
        // GIVEN
        $documents = new AccessDocuments();
        $profiles = new DbalProfileRepository($this->connection, $documents);
        $profile = $documents->profile('{"description": "A.", "types": {"unit": {}}}');
        $profiles->save($profile->named(new ProfileName('a')));
        $profiles->save($profile->named(new ProfileName('other')));
        $this->issuers()->add($issuer = self::issuer('north', profiles: ['a', 'gone']));
        $connection = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());

        // WHEN
        $opened = new DbalIssuerReader($connection, $documents)->find($issuer->identifier);
        $found = array_map(static fn(string $name): ?string => $opened?->profile(new ProfileName($name))?->name->value, ['a', 'gone', 'other']);
        $reads = $connection->reads;
        $connection->close();

        // THEN
        self::assertEquals($issuer, $opened?->issuer);
        self::assertSame([['a', null, null], 1], [$found, $reads]);
        self::assertNull(new DbalIssuerReader($this->connection, $documents)->find(new IssuerIdentifier('HTTPS://login.north.example')));
    }

    public function testNobodySavesWhatSomebodyElseIsReplacing(): void
    {
        // GIVEN
        $this->issuers()->add(self::issuer('north'));
        $other = DriverManager::getConnection($this->connection->getParams());

        // WHEN
        $waited = new DbalWriteTransaction($this->connection)->run(function () use ($other): bool {
            $this->issuers()->replaced(new IssuerName('north'));

            try {
                new DbalWriteTransaction($other, 1)->run(static fn(): mixed => new DbalIssuerRepository($other, new AccessDocuments())->replaced(new IssuerName('north')));

                return false;
            } catch (WriteInterrupted) {
                return true;
            }
        });

        // THEN
        self::assertTrue($waited);
        $other->close();
    }

    public function testOneOfTwoWhoRegisterTheSameIssuerHearsOfTheOther(): void
    {
        // GIVEN
        $other = DriverManager::getConnection($this->connection->getParams());
        $attempts = 0;

        // WHEN
        $found = new DbalWriteTransaction($this->connection)->run(function () use ($other, &$attempts): ?string {
            $replaced = $this->issuers()->replaced(new IssuerName('north'));

            // On SQLite only one of them is in a transaction at a time.
            if (++$attempts === 1 && !$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
                new DbalIssuerRepository($other, new AccessDocuments())->add(self::issuer('north', 'The other.'));
            }

            if ($replaced === null) {
                $this->issuers()->add(self::issuer('north', 'Mine.'));
            }

            return $replaced?->issuer?->description->value;
        });

        // THEN
        self::assertSame($this->connection->getDatabasePlatform() instanceof SQLitePlatform ? [1, null] : [2, 'The other.'], [$attempts, $found]);
        $other->close();
    }

    public function testOnlyOneOfThoseWhoCreateAnIssuerAtOnceDoes(): void
    {
        // GIVEN
        StoredAccess::in(self::getContainer())->token('a', ['unit' => []]);
        $server = new RunningServer('http.pool.num_workers=6');
        $document = static fn(int $who): string => json_encode(['description' => 'By ' . $who, 'issuer' => 'north', 'audience' => 'store', 'keys' => [['id' => 'a', 'algorithm' => 'ES256', 'public_key' => TokenSigner::es256()->publicKey()]], 'profiles' => ['a'], 'actor_claim' => 'sub'], \JSON_THROW_ON_ERROR);

        try {
            for ($round = 0; $round < 15; ++$round) {
                // WHEN
                $statuses = $server->writeAtOnce(array_map(static fn(int $who): array => ['/issuers/north', $document($who), 'PUT', 'Expected-Revision: 0'], range(1, 6)), static fn(): null => null);
                sort($statuses);

                // THEN
                self::assertSame([201, 412, 412, 412, 412, 412], $statuses);
                self::assertEquals([1], $this->connection->fetchFirstColumn('SELECT revision FROM issuers'));
                $this->issuers()->remove(new IssuerName('north'));
            }
        } finally {
            $server->stop();
        }
    }

    private function issuers(): DbalIssuerRepository
    {
        return new DbalIssuerRepository($this->connection, new AccessDocuments());
    }

    /** @param list<string> $profiles */
    private static function issuer(string $name, string $description = 'A.', string $identifier = 'https://login.north.example', array $profiles = ['a'], int $revision = 1): Issuer
    {
        return new AccessDocuments()->issuer(json_encode([
            'description' => $description,
            'issuer' => $identifier,
            'audience' => 'store',
            'keys' => [['id' => 'a', 'algorithm' => 'ES256', 'public_key' => self::KEY]],
            'profiles' => $profiles,
            'profile_claim' => 'p',
            'values' => ['a' => ['fixed' => 2.0], 'b' => ['claim' => 'x']],
            'actor_claim' => 'sub',
        ], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION))->named(new IssuerName($name), new RevisionNumber($revision), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-31 12:00:00 UTC')));
    }
}
