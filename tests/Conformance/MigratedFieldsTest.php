<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\CheckProfile;
use App\Application\Access\SaveProfile;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeDefinitionParser;
use App\Infrastructure\Persistence\DbalProfileRepository;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Tests\Application\Types\Fake\RememberedChanges;
use App\Tests\StoredAccess;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What is seen across a migration of fields that got another name, place or classification, or went. The type "paper" had
 * them and "other" is the same without them, so whatever tells the two apart says something about a hidden field.
 */
final class MigratedFieldsTest extends ObjectsConformanceTestCase
{
    /** By the field: its kind, its classification, and what the first revision has in it. */
    private const array FORMER = [
        'alpha' => ['text', 'secret', 'renamed-1111'],
        'hint' => ['text', 'secret', 'moved-into-2222'],
        'early' => ['text', 'public', 'closed-later-3333'],
        'lost' => ['text', 'public', 'nobody-knows-4444'],
        'day' => ['date', 'secret', '1971-08-23'],
        'plan' => ['file', 'secret', self::PLAN],
        'photo' => ['file', 'public', self::PHOTO],
        'draft' => ['file', 'public', self::DRAFT],
    ];

    private const string PLAN = '0195c1a2-7b3e-7f10-9c44-000000000801';

    private const string PHOTO = '0195c1a2-7b3e-7f10-9c44-000000000802';

    private const string DRAFT = '0195c1a2-7b3e-7f10-9c44-000000000803';

    private const array NEEDLES = ['1111', '2222', '3333', '4444', '1971', '000801', '000802', '000803', 'alpha', 'hint', 'early', 'lost', 'day', 'plan', 'photo', 'draft', 'beta', 'drawing', 'picture'];

    private const string SHARED = '0195c1a2-7b3e-7f10-9c44-000000000804';

    #[TestWith([false])]
    #[TestWith([true])]
    public function testATypeThatHadHiddenFieldsIsLikeOneThatNeverHad(bool $writtenAgain): void
    {
        // GIVEN
        $this->plant($writtenAgain);
        $token = $this->token(['classifications' => ['public' => 'show']]);

        foreach (self::reads() as $path) {
            // WHEN
            $paper = $this->ask($token, $path);

            // THEN
            self::assertSame($this->ask($token, strtr($path, ['paper' => 'other'])), [$paper[0], strtr($paper[1], ['paper' => 'other'])], $path);

            foreach (array_filter(self::NEEDLES, static fn(string $needle): bool => !str_contains($path, $needle)) as $needle) {
                self::assertStringNotContainsString($needle, $paper[1], $path);
            }
        }
    }

    public function testAMaskIsThatOfTheStricterVersion(): void
    {
        // GIVEN
        $this->plant(true);

        // WHEN
        $read = $this->document($this->token(['classifications' => ['public' => 'show', 'secret' => 'mask']]), '/objects/paper/' . self::id(1) . '/revisions/1');

        // THEN
        self::assertEquals(['number' => 1, 'seat' => ['level' => 5], 'tally' => 7, 'later' => '…5555', 'share' => null, 'alpha' => '…1111', 'hint' => '…2222', 'early' => '…3333', 'day' => null, 'plan' => null, 'photo' => null], $read['content']);
        self::assertEqualsCanonicalizing(['/later', '/share', '/alpha', '/hint', '/early', '/day', '/plan', '/photo'], $read['masked']);
    }

    public function testWhoSeesEverythingOfTheTypeSeesTheFieldsThatAreGone(): void
    {
        // GIVEN
        $this->plant(true);
        $token = $this->token(['classifications' => ['public' => 'show', 'secret' => 'show']]);

        // WHEN
        $read = $this->document($token, '/objects/paper/' . self::id(1) . '/revisions/1');

        // THEN
        self::assertEquals(['number' => 1, 'seat' => ['level' => 5], 'tally' => 7, 'later' => 'opened-5555', 'share' => self::SHARED] + array_map(static fn(array $field): string => $field[2], self::FORMER), $read['content']);
        self::assertSame(['content' => ['lost' => 'nobody-knows-4444', 'alpha' => 'renamed-1111']], array_intersect_key($this->document($token, '/objects/paper/' . self::id(1) . '/revisions/1?select=lost,alpha'), ['content' => true]));
        self::assertSame(400, $this->ask($token, '/objects/paper/' . self::id(1) . '/revisions/2?select=alpha')[0]);
        self::assertSame([200, 200, 200, 200], array_map(fn(string $id): int => $this->ask($token, '/files/paper/' . $id)[0], [self::PLAN, self::PHOTO, self::DRAFT, self::SHARED]));
        self::assertSame([
            ['alpha', 'day', 'draft', 'early', 'hint', 'later', 'lost', 'number', 'photo', 'plan', 'seat', 'share', 'tally'],
            ['beta', 'count', 'drawing', 'early', 'later', 'number', 'picture', 'seat', 'share', 'year'],
        ], $this->audited($token));
    }

    /** @param string $now the name of the field that the rule hides */
    #[TestWith(['beta', 'alpha'])]
    #[TestWith(['seat.hint', 'hint'])]
    #[TestWith(['drawing', 'plan'])]
    public function testARuleForAFieldIsAboutItsFormerNameToo(string $now, string $former): void
    {
        // GIVEN
        $this->plant(true);
        $token = $this->token(['classifications' => ['public' => 'show', 'secret' => 'show'], 'fields' => [$now => 'hide']]);

        // WHEN
        $read = $this->document($token, '/objects/paper/' . self::id(1) . '/revisions/1');

        // THEN
        self::assertIsArray($read['content']);
        self::assertArrayNotHasKey($former, $read['content']);
        self::assertArrayHasKey('early', $read['content']);
        // Who does not see everything cannot be told what nobody can judge any more.
        self::assertArrayNotHasKey('lost', $read['content']);
        self::assertNotContains($former, $this->audited($token)[0]);
        self::assertNotContains($now, $this->audited($token)[1]);
        self::assertContains('picture', $this->audited($token)[1]);
        self::assertSame($former === 'plan' ? 404 : 200, $this->ask($token, '/files/paper/' . self::PLAN)[0]);
        self::assertSame(404, $this->ask($token, '/files/paper/' . self::DRAFT)[0]);
    }

    /** The object that is there now shows them, and what it was says less. */
    public function testWhatIsShownOnlySinceTheMigrationIsNotShownOfOlderRevisions(): void
    {
        // GIVEN
        $this->plant(false);
        $token = $this->token(['classifications' => ['public' => 'show']]);
        $object = '/objects/paper/' . self::id(1);

        // THEN
        self::assertEquals(['number' => 1, 'seat' => ['level' => 5], 'count' => 7, 'later' => 'opened-5555', 'share' => self::SHARED], $this->document($token, $object)['content']);
        self::assertEquals(['number' => 1, 'seat' => ['level' => 5], 'tally' => 7], $this->document($token, $object . '/revisions/1')['content']);
        self::assertSame(200, $this->ask($token, '/files/paper/' . self::SHARED)[0]);

        // WHEN
        $this->write($this->connection, 'paper', 1, '{"number": 2}');

        // THEN
        self::assertEquals(['number' => 1, 'seat' => ['level' => 5], 'count' => 7, 'later' => 'opened-5555', 'share' => self::SHARED], $this->document($token, $object . '/revisions/1?content=migrated')['content']);
        self::assertEquals(['number' => 1, 'seat' => ['level' => 5], 'tally' => 7], $this->document($token, $object . '/revisions/1')['content']);
        self::assertSame(200, $this->ask($token, '/files/paper/' . self::SHARED)[0]);
        self::assertSame([['number', 'seat', 'tally'], ['count', 'later', 'number', 'seat', 'share']], $this->audited($token));
    }

    public function testNothingIsLeftOfARevisionOfHiddenFieldsAlone(): void
    {
        // GIVEN
        $this->define('paper', [self::field('alpha', 'text', 'secret')], versioned: true, audited: true);
        $this->write($this->connection, 'paper', 1, '{"alpha": "renamed-1111"}');
        $this->migrateBy('paper', [self::field('beta', 'text', 'public')], [['rename' => ['from' => 'alpha', 'to' => 'beta']]]);
        $token = $this->token(['classifications' => ['public' => 'show']]);
        $object = '/objects/paper/' . self::id(1);

        // WHEN
        $read = $this->ask($token, $object . '/revisions/1');

        // THEN
        self::assertStringContainsString('"content":{}', $read[1]);
        self::assertSame($read, $this->ask($token, $object . '/revisions/1?select=beta'));
        self::assertSame([[]], $this->audited($token));
        self::assertSame(['beta' => 'renamed-1111'], $this->document($token, $object)['content']);
    }

    /** In place nothing changes its name, so a field that was added since is shown without a value. */
    public function testWithinAMajorVersionTheStricterClassificationCounts(): void
    {
        // GIVEN
        $before = [self::field('number', 'integer', 'public'), self::field('opened', 'text', 'secret'), self::field('closed', 'text', 'public'), self::field('plan', 'file', 'secret')];
        $this->define('paper', $before, versioned: true, audited: true);
        $this->upload('paper', 'plan', self::PLAN);
        $this->write($this->connection, 'paper', 1, \sprintf('{"number": 1, "opened": "opened-5555", "closed": "closed-later-3333", "plan": "%s"}', self::PLAN));
        $this->changeType(self::definitionOf('paper', [self::field('number', 'integer', 'public'), self::field('opened', 'text', 'public'), self::field('closed', 'text', 'secret'), self::field('plan', 'file', 'public'), self::field('added', 'text', 'public')], true, true));
        $token = $this->token(['classifications' => ['public' => 'show']]);
        $object = '/objects/paper/' . self::id(1);

        // THEN
        self::assertEquals(['number' => 1, 'opened' => 'opened-5555', 'plan' => self::PLAN, 'added' => null], $this->document($token, $object)['content']);
        self::assertSame(200, $this->ask($token, '/files/paper/' . self::PLAN)[0]);

        // WHEN
        $this->write($this->connection, 'paper', 1, '{"number": 2}');

        // THEN
        self::assertEquals(['number' => 1, 'added' => null], $this->document($token, $object . '/revisions/1')['content']);
        self::assertSame([['number'], ['number', 'opened', 'plan']], $this->audited($token));
        self::assertSame(404, $this->ask($token, '/files/paper/' . self::PLAN)[0]);
        $masked = $this->document($this->token(['classifications' => ['public' => 'show', 'secret' => 'mask']]), $object . '/revisions/1');
        self::assertEquals([['number' => 1, 'opened' => '…5555', 'closed' => '…3333', 'plan' => null, 'added' => null], ['/opened', '/closed', '/plan']], [$masked['content'], $masked['masked']]);
    }

    /** Two migrations are followed one after the other, also when a name comes back for something else. */
    public function testAFieldIsFollowedThroughEveryMigration(): void
    {
        // GIVEN
        $this->define('paper', [self::field('number', 'integer', 'public'), self::field('alpha', 'text', 'public')], versioned: true);
        $this->write($this->connection, 'paper', 1, '{"number": 1, "alpha": "renamed-1111"}');
        $this->migrateBy('paper', [self::field('number', 'integer', 'public'), self::field('beta', 'text', 'public')], [['rename' => ['from' => 'alpha', 'to' => 'beta']]]);
        $this->migrateBy('paper', [self::field('number', 'integer', 'public'), self::field('gamma', 'text', 'secret'), self::field('alpha', 'text', 'public')], [['rename' => ['from' => 'beta', 'to' => 'gamma']]]);
        $token = $this->token(['classifications' => ['public' => 'show']]);
        $object = '/objects/paper/' . self::id(1);

        // THEN
        self::assertSame(['number' => 1], $this->document($token, $object . '/revisions/1')['content']);
        self::assertEquals(['number' => 1, 'alpha' => null], $this->document($token, $object)['content']);
        self::assertSame(['number' => 1, 'alpha' => 'renamed-1111'], $this->document($this->token(['classifications' => ['public' => 'show', 'secret' => 'show']]), $object . '/revisions/1')['content']);
    }

    /** Whoever saves it looked at the former definition, and whoever reads looks at the present one. */
    public function testAProfileThatIsSavedWhileItsTypeChangesOpensNothingItWasNotJudgedBy(): void
    {
        // GIVEN
        $this->define('paper', [self::field('number', 'integer', 'public'), self::field('alpha', 'text', 'public')], versioned: true);
        $this->define('other', [self::field('number', 'integer', 'public')], versioned: true);
        $this->write($this->connection, 'paper', 1, '{"number": 1, "alpha": "renamed-1111"}');
        $token = $this->token(['classifications' => ['public' => 'show']]);
        $path = '/objects/paper/' . self::id(1);
        self::assertSame(200, $this->ask($token, $path)[0]);
        $transaction = self::createStub(WriteTransaction::class);
        $transaction->method('run')->willReturnCallback(function (callable $work): mixed {
            $this->migrateBy('paper', [self::field('number', 'integer', 'public'), self::field('beta', 'text', 'public')], [['rename' => ['from' => 'alpha', 'to' => 'beta']]]);

            return $work();
        });
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        $document = new AccessDocuments()->profile('{"description": "A profile.", "types": {"paper": {"classifications": {"public": "show"}, "fields": {"alpha": "hide"}}}}');

        // WHEN
        new SaveProfile(new CheckProfile($types), $transaction, new DbalProfileRepository($this->connection, new AccessDocuments()), new RememberedChanges(), new MockClock())(new ProfileName('reader'), $document);

        // THEN
        foreach (['', '/revisions/1', '/audit'] as $part) {
            [$status, $body] = $this->ask($token, $path . $part);
            self::assertSame(403, $status, $body);
            self::assertStringNotContainsString('1111', $body);
        }
    }

    /**
     * A name that comes back for another field does not open what was closed.
     *
     * @param array<string, mixed> $rule
     * @param list<string> $former the fields, all of them texts
     * @param list<string> $new
     * @param list<array<string, array<string, string>>> $steps
     * @param list<string> $later the fields of a change in place after it
     */
    #[TestWith([['fields' => ['note' => 'hide']], ['note'], ['remark'], [['rename' => ['from' => 'note', 'to' => 'remark']]], ['remark', 'note']])]
    #[TestWith([['filter' => 'unit == "A"'], ['unit', 'former_unit'], ['unit', 'former_unit'], [['rename' => ['from' => 'unit', 'to' => 'former_unit']], ['rename' => ['from' => 'former_unit', 'to' => 'unit']]], ['unit', 'former_unit']])]
    #[TestWith([['filter' => 'locked == null'], ['locked'], ['locked', 'was_locked'], [['rename' => ['from' => 'locked', 'to' => 'was_locked']]], ['locked', 'was_locked']])]
    #[TestWith([['filter' => 'unit == "A" or number == 1'], ['unit'], ['note'], [['remove' => ['field' => 'unit']]], ['note', 'unit']])]
    public function testARuleHoldsForTheFieldsItWasSavedFor(array $rule, array $former, array $new, array $steps, array $later): void
    {
        // GIVEN
        $this->define('paper', self::numbered($former), versioned: true);
        $this->write($this->connection, 'paper', 1, json_encode(['number' => 1, $former[0] => 'A'], \JSON_THROW_ON_ERROR));
        $rule += ['classifications' => ['public' => 'show']];
        $paths = ['/objects/paper', '/objects/paper/' . self::id(1), '/objects/paper/' . self::id(1) . '/revisions/1'];
        $token = $this->token($rule);
        $asked = fn(string $token): array => array_map(fn(string $path): int => $this->ask($token, $path)[0], $paths);

        // WHEN
        $this->migrateBy('paper', self::numbered($new), $steps);
        $migrated = $asked($token);
        $this->changeType(self::definitionOf('paper', self::numbered($later), versioned: true));

        // THEN
        self::assertSame([[403, 403, 403], [403, 403, 403]], [$migrated, $asked($token)]);
        self::assertNotContains(403, $asked($this->token($rule)));
    }

    /**
     * @param list<string> $texts
     *
     * @return list<array<string, mixed>> a number and the texts
     */
    private static function numbered(array $texts): array
    {
        return [
            self::field('number', 'integer', 'public') + ['filterable' => true],
            ...array_map(static fn(string $name): array => self::field($name, 'text', 'public') + ['filterable' => true, 'max_length' => 20], $texts),
        ];
    }

    private function plant(bool $writtenAgain): void
    {
        $level = self::field('level', 'integer', 'public');
        $seat = ['name' => 'seat', 'kind' => 'structure', 'classification' => 'public', 'description' => 'A field.'];
        $shared = [self::field('number', 'integer', 'public'), $seat + ['fields' => [$level]], self::field('tally', 'integer', 'public'), self::field('later', 'text', 'secret'), self::field('share', 'file', 'secret')];
        $now = [self::field('number', 'integer', 'public'), self::field('count', 'integer', 'public'), self::field('later', 'text', 'public'), self::field('share', 'file', 'public')];
        $former = array_map(static fn(string $name, array $field): array => self::field($name, $field[0], $field[1]), array_keys(self::FORMER), self::FORMER);
        $count = [['rename' => ['from' => 'tally', 'to' => 'count']]];
        $this->define('paper', [...$shared, ...$former], versioned: true, audited: true);
        $this->define('other', $shared, versioned: true, audited: true);
        $shown = ['number' => 1, 'seat' => ['level' => 5], 'tally' => 7, 'later' => 'opened-5555', 'share' => self::SHARED];

        foreach (['plan' => self::PLAN, 'photo' => self::PHOTO, 'draft' => self::DRAFT, 'share' => self::SHARED] as $field => $id) {
            $this->upload('paper', $field, $id);
        }

        $this->upload('other', 'share', self::SHARED);

        foreach (['other' => $shown, 'paper' => $shown + array_map(static fn(array $field): string => $field[2], self::FORMER)] as $type => $content) {
            $this->write($this->connection, $type, 1, json_encode($content, \JSON_THROW_ON_ERROR));
        }

        $this->migrateBy('other', [...$now, $seat + ['fields' => [$level]]], $count);
        $this->migrateBy('paper', [
            ...$now,
            $seat + ['fields' => [$level, self::field('hint', 'text', 'secret')]],
            self::field('beta', 'text', 'secret'),
            self::field('early', 'text', 'secret'),
            // Together the two masks would show the year and the end of the text.
            self::field('year', 'text', 'secret'),
            self::field('drawing', 'file', 'secret'),
            self::field('picture', 'file', 'secret'),
        ], [
            ...$count,
            ['rename' => ['from' => 'alpha', 'to' => 'beta']],
            ['move' => ['from' => 'hint', 'to' => 'seat.hint']],
            ['rename' => ['from' => 'day', 'to' => 'year']],
            ['cast' => ['field' => 'year']],
            ['rename' => ['from' => 'plan', 'to' => 'drawing']],
            ['rename' => ['from' => 'photo', 'to' => 'picture']],
            ['remove' => ['field' => 'lost']],
            ['remove' => ['field' => 'draft']],
        ]);

        if ($writtenAgain) {
            foreach (['other', 'paper'] as $type) {
                $this->write($this->connection, $type, 1, '{"number": 2}');
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<array<string, array<string, string>>> $steps
     */
    private function migrateBy(string $type, array $fields, array $steps): void
    {
        $migrator = new Migrator($this->connection);
        $id = $migrator->start(['name' => $type, 'description' => 'A type.', 'fields' => $fields, 'versioned' => true, 'audited' => $this->type($type)->definition->audited], $steps);
        $migrator->run();
        self::assertSame('switched', $migrator->find($type, $id)->state->value, $migrator->find($type, $id)->obstacle ?? '');
    }

    /** @return array<string, string> */
    private static function field(string $name, string $kind, string $classification): array
    {
        return ['name' => $name, 'kind' => $kind, 'classification' => $classification, 'description' => 'A field.'];
    }

    private function upload(string $type, string $field, string $id): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'file');
        file_put_contents($path, 'secret bytes');
        $request = Request::create('/files/' . $type . '/' . $id . '?field=' . $field, 'PUT', files: ['file' => new UploadedFile($path, 'a.pdf', 'application/pdf', test: true)], server: ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_CALLER_IDENTITY' => 'anna']);
        self::assertSame(201, $this->handle($request)->getStatusCode());
        unlink($path);
    }

    /** @param array<string, mixed> $rule */
    private function token(array $rule): string
    {
        return StoredAccess::in(self::getContainer())->token('reader', ['paper' => $rule, 'other' => array_diff_key($rule, ['fields' => true])]);
    }

    /** @return list<string> */
    private static function reads(): array
    {
        $object = '/objects/paper/' . self::id(1);
        $names = ['alpha', 'beta', 'hint', 'seat{hint}', 'early', 'lost', 'day', 'year', 'plan', 'drawing', 'photo', 'draft'];
        $selected = array_map(static fn(string $name): array => [$object . '?select=' . $name, $object . '/revisions/1?select=' . $name, $object . '/revisions/2?select=' . $name, $object . '/revisions/1?content=migrated&select=' . $name], $names);

        return [
            '/types/paper', '/objects/paper', $object, $object . '/revisions', $object . '/revisions/1', $object . '/revisions/1?select=*', $object . '/revisions/1?content=migrated', $object . '/revisions/2', $object . '/audit', '/changes/paper',
            ...array_map(static fn(string $id): string => '/files/paper/' . $id, [self::PLAN, self::PHOTO, self::DRAFT, self::SHARED]),
            ...array_merge(...$selected),
        ];
    }

    /** @return list<list<string>> the names in each entry, the oldest first */
    private function audited(string $token): array
    {
        $entries = $this->document($token, '/objects/paper/' . self::id(1) . '/audit')['entries'];
        self::assertIsArray($entries);

        return array_reverse(array_values(array_map(static function (mixed $entry): array {
            self::assertIsArray($entry);
            self::assertIsArray($entry['fields']);
            $names = array_map(static fn(mixed $name): string => \is_string($name) ? $name : '', array_values($entry['fields']));
            sort($names);

            return $names;
        }, $entries)));
    }

    /** @return array{int, string} the status and the body */
    private function ask(string $token, string $path): array
    {
        $response = $this->handle(Request::create($path, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]));

        return [$response->getStatusCode(), (string) $response->getContent()];
    }

    /** @return array<string, mixed> */
    private function document(string $token, string $path): array
    {
        [$status, $body] = $this->ask($token, $path);
        self::assertSame(200, $status, $body);
        /** @var array<string, mixed> $document */
        $document = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);

        return $document;
    }

    private function handle(Request $request): Response
    {
        self::assertNotNull(self::$kernel);

        return self::$kernel->handle($request);
    }
}
