<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\DeletionNotKnown;
use App\Application\Objects\Exception\RestoringRefused;
use App\Application\Objects\Exception\RestoringTooLarge;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\RestoredObject;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\StoredFile;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Infrastructure\Persistence\DbalFileRepository;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\TestWith;

/** Customers have addresses, which have notes. Orders point at all of them, and lose that when they are deleted. */
final class RestoreTogetherTest extends ObjectsConformanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $text = ['name' => 'name', 'kind' => 'text', 'max_length' => 20, 'filterable' => true];
        $this->define('customer', [$text], versioned: true, audited: true, erasable: true, unique: [['name']]);
        $this->define('address', [self::reference('owner', 'customer', 'cascade'), $text], versioned: true, erasable: true, unique: [['name']]);
        $this->define('note', [self::reference('address', 'address', 'cascade')], versioned: true, audited: true, erasable: true);
        $this->define('order', [
            $text,
            self::reference('payer', 'customer', 'clear'),
            ['name' => 'delivery', 'kind' => 'structure', 'fields' => [self::reference('to', 'address', 'clear'), ['name' => 'name', 'kind' => 'text']]],
            ['name' => 'others', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'customer', 'on_delete' => 'clear']],
        ], versioned: true);
        $this->put('customer', 1, '{"name":"Anna"}');
        $this->put('customer', 2, '{"name":"Ewa"}');
    }

    public function testEverythingThatWentComesBackAndWhatWasClearedIsSetAgain(): void
    {
        // GIVEN
        $order = '{"name":"a","payer":"1","delivery":{"to":"11","name":"door"},"others":["2","1","2"]}';
        $this->plant();
        $this->put('order', 31, $order);
        $this->delete($this->connection, 'customer', 1);

        // WHEN
        $restored = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame([3, []], [$restored->revision->value, self::left($restored)]);
        self::assertSame(['Anna', 'a', 'b'], [$this->nameOf('customer', 1), $this->nameOf('address', 11), $this->nameOf('address', 12)]);
        self::assertNotNull($this->contentOf('note', 21));
        self::assertJsonStringEqualsJsonString(self::json($order), (string) $this->contentOf('order', 31));
        self::assertSame(['customer 3', 'address 3', 'address 3', 'note 3', 'order 3'], $this->revisions());
        self::assertSame(['create', 'delete', 'restore'], $this->operations('note', 21));
        self::assertSame(['create', 'update', 'update'], $this->operations('order', 31));

        // WHEN
        $again = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame([3, []], [$again->revision->value, self::left($again)]);
        self::assertSame(['customer 3', 'address 3', 'address 3', 'note 3', 'order 3'], $this->revisions());
    }

    public function testWithoutAskingTheOthersAreNamedAndCanFollowLater(): void
    {
        // GIVEN
        $this->plant();
        $this->put('order', 31, '{"name":"a","payer":"1"}');
        $this->delete($this->connection, 'customer', 1);

        // WHEN
        $alone = $this->restoring('customer', 1, 1);

        // THEN
        self::assertSame(['address 11 not_asked', 'address 12 not_asked', 'note 21 not_asked', 'order 31 reference_not_asked'], self::left($alone));
        self::assertNull($this->contentOf('address', 11));

        // WHEN
        $this->put('customer', 1, '{"name":"Ania"}');
        $with = $this->bringBack('customer', 1, 4);

        // THEN
        self::assertSame([4, []], [$with->revision->value, self::left($with)]);
        self::assertSame(['Ania', 'a'], [$this->nameOf('customer', 1), $this->nameOf('address', 11)]);
        self::assertSame([], self::left($this->restoring('customer', 1, 4)));
        self::assertStringContainsString(self::id(1), (string) $this->contentOf('order', 31));
    }

    public function testWhatCannotComeBackIsNamedWithTheReason(): void
    {
        // GIVEN
        $this->plant();
        $this->put('address', 13, '{"owner":"1","name":"c"}');
        $this->put('address', 14, '{"owner":"1","name":"d"}');
        $this->put('note', 22, '{"address":"12"}');
        $this->put('note', 23, '{"address":"13"}');
        $this->put('order', 41, '{"delivery":{"to":"11"}}');
        $this->put('order', 42, '{"payer":"1","delivery":{"to":"11"}}');
        $this->delete($this->connection, 'customer', 1);
        $this->delete($this->connection, 'address', 11, erase: true);
        $this->restoring('customer', 1, 1);
        $this->restoring('address', 12, 1);
        $this->restoring('address', 13, 1);
        $this->restoring('address', 14, 1);
        $this->put('address', 14, '{"owner":"1","name":"new"}');
        $this->delete($this->connection, 'address', 13);

        // WHEN
        $restored = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame(['address 11 erased', 'address 13 changed_since', 'note 21 erased', 'note 23 without_owner', 'order 41 target_not_back', 'order 42 target_not_back'], self::left($restored));
        self::assertSame(self::json('{"payer":"1"}'), $this->contentOf('order', 42));
        self::assertNotNull($this->contentOf('note', 22));
        self::assertSame('new', $this->nameOf('address', 14));
        self::assertNull($this->contentOf('address', 13));

        // WHEN
        $this->bringBack('address', 13, 1);

        // THEN
        self::assertNotNull($this->contentOf('address', 13));
    }

    public function testOnlyWhatIsBelowTheObjectComesBack(): void
    {
        // GIVEN
        $this->plant();
        $this->delete($this->connection, 'customer', 1);

        // WHEN
        $refusal = $this->refused(fn(): RestoredObject => $this->bringBack('address', 11, 1));

        // THEN
        self::assertSame(['address 11 /owner object.no_such_target'], $refusal);
        self::assertNull($this->contentOf('note', 21));

        // WHEN
        $this->restoring('customer', 1, 1);
        $restored = $this->bringBack('address', 11, 1);

        // THEN
        self::assertSame([], self::left($restored));
        self::assertNotNull($this->contentOf('note', 21));
        self::assertNull($this->contentOf('address', 12));
    }

    public function testAClearedReferenceComesBackOnlyWhenTheObjectIsAsTheDeletionLeftIt(): void
    {
        // GIVEN
        $this->plant();

        foreach ([31, 32, 33] as $number) {
            $this->put('order', $number, '{"name":"a","payer":"1","others":["1"]}');
        }

        $this->delete($this->connection, 'customer', 1);
        $this->put('order', 31, '{"name":"b"}');
        $this->restoring('customer', 1, 1);
        $this->put('order', 32, '{"name":"c","payer":"1","others":["1"]}');
        $this->delete($this->connection, 'order', 33);

        // WHEN
        $restored = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame(['order 31 changed_since', 'order 33 changed_since'], self::left($restored));
        self::assertSame(['order 3', 'order 3', 'order 3'], \array_slice($this->revisions(), 4));
    }

    public function testAnObjectThatTwoDeletionsClearedGetsBackWhatItLostInTheLastOne(): void
    {
        // GIVEN
        $this->put('order', 31, '{"payer":"1","others":["2"]}');
        $this->delete($this->connection, 'customer', 1);
        $this->delete($this->connection, 'customer', 2);

        // WHEN
        $first = $this->bringBack('customer', 1, 1);
        $second = $this->bringBack('customer', 2, 1);

        // THEN
        self::assertSame(['order 31 changed_since'], self::left($first));
        self::assertSame([], self::left($second));
        self::assertSame(self::json('{"others":["2"]}'), $this->contentOf('order', 31));
    }

    public function testEachDeletionOfARequestIsOneOfItsOwn(): void
    {
        // GIVEN
        $this->plant();
        $this->put('address', 13, '{"owner":"2","name":"c"}');
        $this->put('order', 31, '{"payer":"1","others":["2"]}');
        $this->writeTogether($this->connection, self::json('{"writes":[{"delete":{"type":"customer","id":"1"}},{"delete":{"type":"address","id":"11"}},{"delete":{"type":"customer","id":"2"}}]}'));

        // WHEN
        $one = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame([], self::left($one));
        self::assertSame(self::json('{"payer":"1"}'), $this->contentOf('order', 31));
        self::assertSame([null, null, null], [$this->contentOf('address', 11), $this->contentOf('note', 21), $this->contentOf('address', 13)]);
        self::assertSame('b', $this->nameOf('address', 12));

        // WHEN
        $this->bringBack('address', 11, 1);
        $two = $this->bringBack('customer', 2, 1);

        // THEN
        self::assertNotNull($this->contentOf('note', 21));
        self::assertSame('c', $this->nameOf('address', 13));
        self::assertSame(['order 31 changed_since'], self::left($two));
    }

    public function testEverythingThatIsInTheWayIsNamedAndNothingIsRestored(): void
    {
        // GIVEN
        $this->plant();
        $this->put('address', 13, '{"owner":"1","name":"longer"}');
        $this->delete($this->connection, 'customer', 1);
        $this->put('address', 15, '{"owner":"2","name":"a"}');
        $this->put('address', 16, '{"owner":"2","name":"b"}');
        $before = $this->revisions();

        // WHEN
        $taken = $this->refused(fn(): RestoredObject => $this->bringBack('customer', 1, 1));

        // THEN
        self::assertSame(['address 11 /name object.value_taken 15', 'address 12 /name object.value_taken 16'], $taken);
        self::assertSame($before, $this->revisions());
        self::assertNull($this->contentOf('customer', 1));
    }

    public function testAContentThatDoesNotFitItsTypeAnyMoreRefusesAll(): void
    {
        // GIVEN
        $this->plant();
        $this->put('address', 13, '{"owner":"2","name":"c"}');
        $this->delete($this->connection, 'customer', 1);
        $fields = [self::reference('owner', 'customer', 'cascade'), ['name' => 'title', 'kind' => 'text', 'max_length' => 20]];
        $definition = ['name' => 'address', 'description' => 'A type.', 'versioned' => true, 'erasable' => true, 'fields' => array_map(self::described(...), $fields)];
        $migrator = new Migrator($this->connection);
        $migrator->start($definition, [['rename' => ['from' => 'name', 'to' => 'title']]]);
        $migrator->run();

        // WHEN
        $refusal = $this->refused(fn(): RestoredObject => $this->bringBack('customer', 1, 1));

        // THEN
        self::assertCount(2, $refusal);
        self::assertStringStartsWith('address 11 /name ', $refusal[0]);
        self::assertStringStartsWith('address 12 /name ', $refusal[1]);
        self::assertNull($this->contentOf('customer', 1));
        self::assertSame(3, $this->restoring('customer', 1, 1)->revision->value);
    }

    public function testATypeWithoutRevisionsInTheMiddleStaysDeletedWithWhatDependsOnIt(): void
    {
        // GIVEN
        $this->define('contract', [self::reference('customer', 'customer', 'cascade')], erasable: true);
        $this->define('annex', [self::reference('contract', 'contract', 'cascade')], versioned: true, erasable: true);
        $this->define('remark', [self::reference('customer', 'customer', 'clear')]);
        $this->put('contract', 41, '{"customer":"1"}');
        $this->put('annex', 51, '{"contract":"41"}');
        $this->put('remark', 61, '{"customer":"1"}');
        $this->delete($this->connection, 'customer', 1);

        // WHEN
        $restored = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame(['annex 51 without_owner', 'contract 41 nothing_kept', 'remark 61 nothing_kept'], self::left($restored));
        self::assertSame('Anna', $this->nameOf('customer', 1));
        self::assertNull($this->contentOf('annex', 51));
    }

    public function testADeletionFromBeforeTheUpgradeIsNotKnown(): void
    {
        // GIVEN
        $this->plant();
        $this->delete($this->connection, 'customer', 1);

        foreach (['customer', 'address', 'note'] as $type) {
            $this->connection->executeStatement(\sprintf('DELETE FROM data_%s_deletions', $type));
        }

        $refused = false;

        // WHEN
        try {
            $this->bringBack('customer', 1, 1);
        } catch (DeletionNotKnown) {
            $refused = true;
        }

        $alone = $this->restoring('customer', 1, 1);

        // THEN
        self::assertTrue($refused);
        self::assertSame(['not_known'], self::left($alone));

        // WHEN
        $this->restoring('address', 11, 1);
        $this->delete($this->connection, 'customer', 1);
        $known = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame([], self::left($known));
        self::assertSame('a', $this->nameOf('address', 11));
        self::assertNull($this->contentOf('address', 12));
    }

    public function testTypesFromBeforeTheUpgradeRememberTheirNextDeletion(): void
    {
        // GIVEN
        $this->define('contract', [['name' => 'objects', 'kind' => 'list', 'of' => ['kind' => 'integer']]]);
        $this->plant();
        $types = ['customer', 'address', 'note', 'order', 'contract'];

        foreach ($types as $type) {
            $this->connection->executeStatement(\sprintf('DROP TABLE data_%s_deletions', $type));
        }

        $upgrade = static function (self $test): void {
            $test->connection->executeStatement("DELETE FROM migration_versions WHERE version LIKE '%Version20270101180000'");
            self::migrate();
        };

        // WHEN
        $upgrade($this);

        // THEN
        self::assertSame([], $this->differences());

        // WHEN
        $this->connection->executeStatement('DROP TABLE data_note_deletions');
        $upgrade($this);
        $this->delete($this->connection, 'customer', 1);
        $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame([], $this->differences());
        self::assertNotNull($this->contentOf('note', 21));
    }

    public function testAnObjectThatWasNeverDeletedTakesNothingAlong(): void
    {
        // GIVEN
        $this->put('customer', 1, '{"name":"Ania"}');

        // WHEN
        $restored = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame([3, [], 'Anna'], [$restored->revision->value, self::left($restored), $this->nameOf('customer', 1)]);
    }

    public function testWhatIsRememberedOfAnErasureIsNoMoreThanTheRegistryKeeps(): void
    {
        // GIVEN
        $this->plant();
        $this->put('customer', 1, '{"name":"secret"}');
        $this->delete($this->connection, 'customer', 1);

        // WHEN
        $this->delete($this->connection, 'customer', 1, erase: true);

        // THEN
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM data_customer_deletions');
        self::assertCount(1, $rows);
        self::assertSame([self::id(1), null, null], [$rows[0]['object_id'], $rows[0]['owner_type'], $rows[0]['owner_id']]);
        self::assertEquals([1], $this->connection->fetchFirstColumn('SELECT COUNT(*) FROM data_customer_objects WHERE id = ?', [self::id(1)]));
        self::assertStringNotContainsString('secret', json_encode($rows, \JSON_THROW_ON_ERROR));
    }

    #[TestWith(['order', 31, '{"payer":"2"}'])]
    #[TestWith(['customer', 2, '{"name":"a"}'])]
    public function testWhatOthersChangeMeanwhileIsNotOverwritten(string $type, int $number, string $json): void
    {
        // GIVEN
        $this->put('address', 11, '{"owner":"1","name":"a"}');
        $this->put('order', 31, '{"payer":"1"}');
        $this->delete($this->connection, 'customer', 1);
        $sqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        $other = $sqlite ? $this->connection : $this->otherConnection();
        $met = null;

        // WHEN
        try {
            $this->restoring('customer', 1, 1, withDeleted: true, meanwhile: function () use ($other, $type, $number, $json): void {
                $this->write($other, $type, $number, self::json($json));
            });
        } catch (WriteInterrupted $met) {
        }

        // THEN
        self::assertSame($type === 'order', $met !== null);
        self::assertSame($type === 'order' ? null : 'Anna', $this->nameOf('customer', 1));
        // There the other write is a part of the transaction and goes back with it.
        self::assertSame(self::json(match (true) {
            $type !== 'order' => '{"payer":"1"}',
            $sqlite => '{}',
            default => '{"payer":"2"}',
        }), $this->contentOf('order', 31));
    }

    public function testFilesComeBackWithTheirObjectsUnlessTheyAreGone(): void
    {
        // GIVEN
        $this->define('scan', [self::reference('customer', 'customer', 'cascade'), ['name' => 'file', 'kind' => 'file']], versioned: true, erasable: true);
        $files = new DbalFileRepository($this->connection);

        foreach ([71, 72] as $number) {
            $files->add($this->type('scan'), StoredFile::upload(new FileId(self::id($number)), new FieldPath('file'), new FileFacts(new FileName('a.txt'), new MediaType('text/plain'), new FileSize(1), new FileHash(str_repeat('a', 64))), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-29 11:00:00'))));
            $this->connection->executeStatement("UPDATE data_scan_files SET state = 'stored' WHERE id = ?", [self::id($number)]);
            $this->put('scan', $number, \sprintf('{"customer":"1","file":"%d"}', $number));
        }

        $this->delete($this->connection, 'customer', 1);
        $this->connection->executeStatement("UPDATE data_scan_files SET state = 'removing' WHERE id = ?", [self::id(72)]);

        // WHEN
        $refusal = $this->refused(fn(): RestoredObject => $this->bringBack('customer', 1, 1));
        $this->connection->executeStatement("UPDATE data_scan_files SET state = 'stored' WHERE id = ?", [self::id(72)]);
        $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame(['scan 72 /file object.no_such_file'], $refusal);
        self::assertSame(self::json('{"customer":"1","file":"71"}'), $this->contentOf('scan', 71));
    }

    public function testContentsAreNotReadWhenTheyAreTooLongTogether(): void
    {
        // GIVEN
        $numbers = range(101, 116);

        foreach ($numbers as $number) {
            $this->put('address', $number, \sprintf('{"owner":"1","name":"%d"}', $number));
        }

        $this->delete($this->connection, 'customer', 1);
        $pad = function (int $number, int $length): void {
            /** @var string $content */
            $content = $this->connection->fetchOne('SELECT content FROM data_address_revisions WHERE object_id = ? AND rev = 1', [self::id($number)]);
            $this->connection->executeStatement('UPDATE data_address_revisions SET content = ? WHERE object_id = ? AND rev = 1', [str_pad(rtrim($content), $length), self::id($number)]);
        };

        foreach ($numbers as $number) {
            $pad($number, 1024 ** 2);
        }

        $pad(101, 1024 ** 2 + 1);
        $refused = false;

        // WHEN
        try {
            $this->bringBack('customer', 1, 1);
        } catch (RestoringTooLarge) {
            $refused = true;
        }

        $pad(101, 1024 ** 2);

        // THEN
        self::assertTrue($refused);
        self::assertSame([], self::left($this->bringBack('customer', 1, 1)));
        self::assertSame('101', $this->nameOf('address', 101));
    }

    public function testAMigrationIsNotUndoneByAReferenceThatComesBack(): void
    {
        // GIVEN
        $this->define('visit', [self::reference('customer', 'customer', 'clear'), ['name' => 'hours', 'kind' => 'integer']], versioned: true);
        $this->put('visit', 81, '{"customer":"1","hours":2}');
        $this->put('visit', 82, '{"customer":"1"}');
        $this->delete($this->connection, 'customer', 1);
        $definition = ['name' => 'visit', 'description' => 'A type.', 'versioned' => true, 'fields' => array_map(self::described(...), [self::reference('customer', 'customer', 'clear'), ['name' => 'hours', 'kind' => 'integer'], ['name' => 'minutes', 'kind' => 'integer']])];
        $migrator = new Migrator($this->connection);
        $migrator->start($definition, [['set' => ['field' => 'minutes', 'value' => 'old.hours * 60']]]);
        $migrator->run();

        // WHEN
        $restored = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertSame(['visit 81 changed_since'], self::left($restored));
        self::assertSame(['{"hours":2,"minutes":120}', self::json('{"customer":"1"}')], [$this->contentOf('visit', 81), $this->contentOf('visit', 82)]);
    }

    /**
     * @param array{string, string} $before
     * @param list<array<string, array<string, string>>> $steps
     * @param array{string, string} $after
     */
    #[TestWith([['hours', 'customer'], [['rename' => ['from' => 'hours', 'to' => 'time']]], ['time', 'customer'], '{"time":2}'])]
    #[TestWith([['hours', 'customer'], [['rename' => ['from' => 'customer', 'to' => 'visited']]], ['hours', 'visited'], '{"hours":2}'])]
    public function testWhatIsLeftOfAMigratedObjectDoesNotRefuseTheOthers(array $before, array $steps, array $after, string $left): void
    {
        // GIVEN
        $fields = static fn(string $hours, string $customer): array => [['name' => $hours, 'kind' => 'integer'], self::reference($customer, 'customer', 'clear')];
        $this->plant();
        $this->define('visit', $fields(...$before), versioned: true);
        $this->put('visit', 81, '{"customer":"1","hours":2}');
        $this->delete($this->connection, 'customer', 1);
        $migrator = new Migrator($this->connection);
        $migrator->start(['name' => 'visit', 'description' => 'A type.', 'versioned' => true, 'fields' => array_map(self::described(...), $fields(...$after))], $steps);
        $migrator->run();

        // WHEN
        $alone = $this->restoring('customer', 1, 1);
        $restored = $this->bringBack('customer', 1, 1);

        // THEN
        self::assertContains('visit 81 changed_since', self::left($alone));
        self::assertSame(['visit 81 changed_since'], self::left($restored));
        self::assertSame('a', $this->nameOf('address', 11));
        self::assertSame($left, $this->contentOf('visit', 81));
    }

    public function testAWriteThatMayRestoreBringsADeletedObjectBack(): void
    {
        // GIVEN
        $this->plant();
        $this->delete($this->connection, 'customer', 1);

        // WHEN
        $this->write($this->connection, 'customer', 1, '{"name":"Ania"}', restore: true);

        // THEN
        self::assertSame('Ania', $this->nameOf('customer', 1));
        self::assertSame(['create', 'delete', 'restore'], $this->operations('customer', 1));
        self::assertSame([null], $this->connection->fetchFirstColumn('SELECT restored_rev FROM data_customer_revisions WHERE object_id = ? AND rev = 3', [self::id(1)]));
        self::assertSame([], self::left($this->bringBack('customer', 1, 3)));
        self::assertSame(['Ania', 'a'], [$this->nameOf('customer', 1), $this->nameOf('address', 11)]);
    }

    /** @param int $addresses besides their customer */
    #[TestWith([999, true])]
    #[TestWith([1000, false])]
    public function testThereIsALimitToWhatComesBackTogether(int $addresses, bool $isAllowed): void
    {
        // GIVEN
        $puts = array_map(static fn(int $number): string => \sprintf('{"put":{"type":"address","id":"%d","content":{"owner":"1","name":"%1$d"}}}', $number), range(1001, 1000 + $addresses));
        $this->writeTogether($this->connection, self::json('{"writes":[' . implode(',', $puts) . ']}'));
        $this->deleteInTwo($addresses);

        // WHEN
        try {
            $restored = $this->bringBack('customer', 1, 1);
        } catch (RestoringTooLarge) {
            $restored = null;
        }

        // THEN
        self::assertSame($isAllowed, $restored !== null);
        self::assertEquals([$isAllowed ? $addresses : 0], $this->connection->fetchFirstColumn('SELECT COUNT(*) FROM data_address_v1'));
    }

    /** A deletion has the same limit, so one more row is remembered than one could make. */
    private function deleteInTwo(int $addresses): void
    {
        if ($addresses === 1000) {
            $this->delete($this->connection, 'address', 2000);
        }

        $this->delete($this->connection, 'customer', 1);

        if ($addresses === 1000) {
            $this->connection->executeStatement('UPDATE data_address_deletions SET deletion_id = (SELECT deletion_id FROM data_customer_deletions), owner_type = ?, owner_id = ? WHERE object_id = ?', ['customer', self::id(1), self::id(2000)]);
        }
    }

    private function plant(): void
    {
        $this->put('address', 11, '{"owner":"1","name":"a"}');
        $this->put('address', 12, '{"owner":"1","name":"b"}');
        $this->put('note', 21, '{"address":"11"}');
    }

    private function put(string $type, int $number, string $json): void
    {
        $this->write($this->connection, $type, $number, self::json($json));
    }

    private function bringBack(string $type, int $number, int $revision): RestoredObject
    {
        return $this->restoring($type, $number, $revision, withDeleted: true);
    }

    private function nameOf(string $type, int $number): ?string
    {
        $content = json_decode($this->contentOf($type, $number) ?? '{}', true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($content);
        $name = $content['name'] ?? null;

        return \is_string($name) ? $name : null;
    }

    /** @return list<string> of all objects but the second customer */
    private function revisions(): array
    {
        $found = [];

        foreach (['customer', 'address', 'note', 'order'] as $type) {
            /** @var int|numeric-string $revision */
            foreach ($this->connection->fetchFirstColumn(\sprintf('SELECT rev FROM data_%s_objects WHERE id <> ? ORDER BY id', $type), [self::id(2)]) as $revision) {
                $found[] = $type . ' ' . $revision;
            }
        }

        return $found;
    }

    /** @return list<mixed> */
    private function operations(string $type, int $number): array
    {
        return $this->connection->fetchFirstColumn(\sprintf('SELECT operation FROM data_%s_changes WHERE object_id = ? ORDER BY seq', $type), [self::id($number)]);
    }

    /** @return list<string> */
    private static function left(RestoredObject $restored): array
    {
        $left = [];

        foreach ($restored->left as $one) {
            $left[] = ($one->key === null ? '' : $one->key->type->value . ' ' . (int) substr($one->key->id->value, -12) . ' ') . substr($one->reason->value, \strlen('restore.'));
        }

        sort($left);

        return $left;
    }

    /**
     * @param \Closure(): RestoredObject $restore
     *
     * @return list<string>
     */
    private function refused(\Closure $restore): array
    {
        try {
            $restore();
        } catch (RestoringRefused $refusal) {
            $found = [];

            foreach ($refusal->findings as $one) {
                $found[] = $one->key->type->value . ' ' . (int) substr($one->key->id->value, -12) . ' ' . $one->error->pointer->toString() . ' ' . $one->error->code . ($one->holder === null ? '' : ' ' . (int) substr($one->holder->value, -12));
            }

            return $found;
        }

        self::fail('It was restored.');
    }

    /** @return array<string, mixed> */
    private static function reference(string $name, string $to, string $rule): array
    {
        return ['name' => $name, 'kind' => 'reference', 'to' => $to, 'on_delete' => $rule, 'required' => $rule === 'cascade', 'classification' => 'public', 'description' => 'A field.'];
    }

    /** @param string $json with a number in quotes for each id */
    private static function json(string $json): string
    {
        return (string) preg_replace_callback('~(?<!"name":)"(\d+)"~', static fn(array $match): string => '"' . self::id((int) $match[1]) . '"', $json);
    }
}
