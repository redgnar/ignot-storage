<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\ProfileSummary;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\PageSize;
use App\Domain\Access\AccessGrant;
use App\Domain\Access\AccessToken;
use App\Domain\Access\AccessTokenHash;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\FileScope;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ReplacedProfile;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Objects\Signature;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalAccessReader;
use App\Infrastructure\Persistence\DbalAccessTokenRepository;
use App\Infrastructure\Persistence\DbalProfileCatalogue;
use App\Infrastructure\Persistence\DbalProfileRepository;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\TestWith;

final class AccessTest extends ConformanceTestCase
{
    public function testAProfileIsReadAsItWasSaved(): void
    {
        // GIVEN
        $profiles = self::profiles($this->connection);
        $first = self::profile('worker', '{"description": "Żółć 🙂", "parameters": ["unit"], "types": {"contract": {"filter": "unit == given.unit and city != \'ł\'", "classifications": {"pii": "mask"}, "fields": {"place.city": "hide"}}, "unit": {}}}');
        $second = new AccessDocuments()->profile('{"description": "B.", "types": {"unit": {}}}')->named(new ProfileName('worker'), revision: new RevisionNumber(2));

        // WHEN
        $profiles->add($first, self::signature());
        $found = $profiles->find($first->name);
        $profiles->save($second, self::signature());

        // THEN
        self::assertEquals($first, $found);
        self::assertEquals($second, $profiles->find($first->name));
        self::assertEquals($second, $profiles->hold($first->name));
        self::assertEquals(new ReplacedProfile(new RevisionNumber(2), $second), $profiles->replaced($first->name));
        self::assertNull($profiles->find(new ProfileName('nobody')));
        self::assertSame([true, false], [$profiles->remove($first->name), $profiles->remove($first->name)]);
        self::assertNull($profiles->find($first->name));
    }

    public function testAProfileThatCanNoLongerBeReadCanBeReplaced(): void
    {
        // GIVEN
        $profiles = self::profiles($this->connection);
        $profile = self::profile('worker', '{"description": "A.", "types": {"unit": {}}}');
        $this->connection->insert('profiles', ['name' => 'worker', 'description' => 'A.', 'document' => '{}']);

        // WHEN
        $replaced = $profiles->replaced($profile->name);
        $profiles->save($profile, self::signature());

        // THEN
        self::assertEquals(new ReplacedProfile(new RevisionNumber(1), null), $replaced);
        self::assertEquals($profile, $profiles->find($profile->name));
    }

    public function testProfilesAreListedInTheOrderOfBytes(): void
    {
        // GIVEN
        foreach (['orders', 'a_b', 'order_line', 'a1'] as $name) {
            self::profiles($this->connection)->add(self::profile($name, \sprintf('{"description": "About %s.", "types": {"unit": {}}}', $name)), self::signature());
        }

        // WHEN
        $all = iterator_to_array(new DbalProfileCatalogue($this->connection)->list(new PageSize(4), null));
        $page = iterator_to_array(new DbalProfileCatalogue($this->connection)->list(new PageSize(1), new ProfileName('a1')));

        // THEN
        $name = static fn(ProfileSummary $profile): string => $profile->name->value;
        self::assertSame(['a1', 'a_b', 'order_line', 'orders'], array_map($name, $all));
        self::assertSame(['a_b', 'order_line'], array_map($name, $page));
        self::assertSame('About a_b.', $page[0]->description->value);
    }

    /** The locale of the image orders like bytes too, so the order alone would not show a missing collation. */
    public function testPostgreSqlOrdersNamesByBytesInAnyLocale(): void
    {
        // WHEN
        $collation = $this->connection->createSchemaManager()->introspectTable('profiles')->getColumn('name')->getPlatformOptions()['collation'] ?? null;

        // THEN
        self::assertSame($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'C' : $collation, $collation);
    }

    public function testATokenIsReadAsItWasIssued(): void
    {
        // GIVEN
        self::profiles($this->connection)->add(self::profile('worker'), self::signature());
        $tokens = new DbalAccessTokenRepository($this->connection);
        $access = new DbalAccessReader($this->connection, new AccessDocuments());
        $values = new GivenValues(...array_map(
            static fn(string $name, string|int|float|bool $value): GivenValue => new GivenValue(new ParameterName($name), $value),
            ['a', 'b', 'c', 'd'],
            ['zażółć "🙂"', \PHP_INT_MAX, 2.0, false],
        ));
        $plain = self::token('a', 'worker', '2026-12-31 13:00:00 +01:00');
        $whole = self::token('b', 'worker', '2027-01-01 12:00:00 UTC', $values, new FileScope(new TypeName('contract'), new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), new FieldPath('place.scan')));

        // WHEN
        $tokens->add($plain);
        $tokens->add($whole);

        // THEN
        self::assertEquals($plain, $access->find($plain->hash)?->token);
        self::assertEquals($whole, $access->find($whole->hash)?->token);
        self::assertEquals(self::profile('worker'), $access->find($plain->hash)?->profile);
        self::assertSame(2.0, iterator_to_array($access->find($whole->hash)->token->grant->values ?? [])[2]->value);
        self::assertNull($access->find(self::hash('c')));
    }

    public function testATokenAndItsProfileTakeOneQuery(): void
    {
        // GIVEN
        self::profiles($this->connection)->add(self::profile('worker'), self::signature());
        new DbalAccessTokenRepository($this->connection)->add(self::token('a', 'worker', '2026-12-31 13:00:00 UTC'));
        $connection = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());

        // WHEN
        $access = new DbalAccessReader($connection, new AccessDocuments())->find(self::hash('a'));
        $connection->close();

        // THEN
        self::assertSame(['worker', 1], [$access?->profile->name->value, $connection->reads]);
    }

    #[TestWith(['tokens', ['only_type' => 'contract']])]
    #[TestWith(['tokens', ['only_type' => 'contract', 'only_id' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11']])]
    #[TestWith(['tokens', ['only_file' => 'scan']])]
    #[TestWith(['tokens', ['given' => '[']])]
    #[TestWith(['profiles', ['document' => '{}']])]
    #[TestWith(['profiles', ['document' => 'x']])]
    public function testWhatIsStoredWrongOpensNothing(string $where, mixed $columns): void
    {
        // GIVEN
        self::assertIsArray($columns);
        self::profiles($this->connection)->add(self::profile('worker'), self::signature());
        new DbalAccessTokenRepository($this->connection)->add(self::token('a', 'worker', '2026-12-31 13:00:00 UTC'));
        $table = $where === 'tokens' ? 'access_tokens' : 'profiles';

        foreach ($columns as $column => $value) {
            $this->connection->executeStatement(\sprintf('UPDATE %s SET %s = ?', $table, $column), [$value]);
        }

        // THEN
        $this->expectException($columns === ['given' => '['] ? \JsonException::class : \LogicException::class);

        // WHEN
        new DbalAccessReader($this->connection, new AccessDocuments())->find(self::hash('a'));
    }

    public function testTokensGoOneByOneByTheirEndOrWithTheirProfile(): void
    {
        // GIVEN
        self::profiles($this->connection)->add(self::profile('worker'), self::signature());
        self::profiles($this->connection)->add(self::profile('auditor'), self::signature());
        $tokens = new DbalAccessTokenRepository($this->connection);

        foreach ([['1', 'worker', '12:00:00'], ['2', 'worker', '12:00:01'], ['3', 'worker', '13:00:00'], ['4', 'auditor', '13:00:00'], ['5', 'auditor', '13:00:00']] as [$digit, $profile, $end]) {
            $tokens->add(self::token($digit, $profile, '2026-12-31 ' . $end . ' UTC'));
        }

        // WHEN
        $removed = $tokens->removeEnded(new \DateTimeImmutable('2026-12-31 13:00:00.5 +01:00'));
        $tokens->remove(self::hash('5'));
        $left = $this->left();
        self::profiles($this->connection)->remove(new ProfileName('worker'));

        // THEN
        self::assertSame(1, $removed);
        self::assertSame(['2', '3', '4'], $left);
        self::assertSame(['4'], $this->left());
    }

    public function testATokenNeedsItsProfile(): void
    {
        // THEN
        $this->expectException(ForeignKeyConstraintViolationException::class);

        // WHEN
        new DbalAccessTokenRepository($this->connection)->add(self::token('1', 'nobody', '2026-12-31 12:00:00 UTC'));
    }

    public function testAProfileIsNotDeletedWhileATokenIsIssuedForIt(): void
    {
        // GIVEN
        $worker = new ProfileName('worker');
        self::profiles($this->connection)->add(self::profile('worker'), self::signature());
        $other = DriverManager::getConnection($this->connection->getParams());

        if ($other->getDatabasePlatform() instanceof SQLitePlatform) {
            // The connection of the service has it from its middleware.
            $other->executeStatement('PRAGMA foreign_keys = ON');
        }

        $delete = static fn(): bool => new DbalWriteTransaction($other, 1)->run(static fn(): bool => self::profiles($other)->remove($worker));

        // WHEN
        $refused = new DbalWriteTransaction($this->connection)->run(function () use ($worker, $delete): bool {
            self::profiles($this->connection)->hold($worker);

            try {
                $delete();
                $refused = false;
            } catch (WriteInterrupted) {
                $refused = true;
            }

            new DbalAccessTokenRepository($this->connection)->add(self::token('1', 'worker', '2026-12-31 12:00:00 UTC'));

            return $refused;
        });

        // THEN
        self::assertTrue($refused);
        self::assertSame(['1'], $this->left());
        self::assertTrue($delete());
        self::assertSame([], $this->left());
        $other->close();
    }

    public function testOfTwoWhoSaveAProfileOneWaitsForTheOther(): void
    {
        // GIVEN
        $worker = new ProfileName('worker');
        self::profiles($this->connection)->add(self::profile('worker'), self::signature());
        $other = DriverManager::getConnection($this->connection->getParams());

        // WHEN
        $refused = new DbalWriteTransaction($this->connection)->run(function () use ($worker, $other): bool {
            self::profiles($this->connection)->replaced($worker);

            try {
                new DbalWriteTransaction($other, 1)->run(static fn(): ?ReplacedProfile => self::profiles($other)->replaced($worker));
            } catch (WriteInterrupted) {
                return true;
            }

            return false;
        });

        // THEN
        self::assertTrue($refused);
        $other->close();
    }

    private static function profiles(Connection $connection): DbalProfileRepository
    {
        return new DbalProfileRepository($connection, new AccessDocuments());
    }

    private static function profile(string $name, string $document = '{"description": "A.", "types": {"unit": {}}}'): Profile
    {
        return new AccessDocuments()->profile($document)->named(new ProfileName($name));
    }

    private static function token(string $digit, string $profile, string $end, GivenValues $values = new GivenValues(), ?FileScope $only = null): AccessToken
    {
        return new AccessToken(self::hash($digit), new AccessGrant(new ProfileName($profile), $values, new CallerIdentity('u-17'), $only), new \DateTimeImmutable($end));
    }

    private static function hash(string $digit): AccessTokenHash
    {
        return new AccessTokenHash(str_repeat($digit, 64));
    }

    /** @return list<string> the digit each hash is made of */
    private function left(): array
    {
        /** @var list<string> $hashes */
        $hashes = $this->connection->fetchFirstColumn('SELECT hash FROM access_tokens ORDER BY hash');

        return array_map(static fn(string $hash): string => $hash[0], $hashes);
    }

    private static function signature(?string $by = null): Signature
    {
        return new Signature($by === null ? null : new CallerIdentity($by), new \DateTimeImmutable('2026-12-31 13:00:00 +01:00'));
    }
}
