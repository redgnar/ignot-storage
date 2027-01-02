<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\RestartChanges;
use App\Infrastructure\Persistence\DbalStoreMarks;
use App\Tests\StoredAccess;

/** A program that keeps a copy as docs/connecting.md says, and asks for nothing else. */
final class FollowingTest extends ObjectsConformanceTestCase
{
    private const array NUMBER = ['name' => 'number', 'kind' => 'integer', 'filterable' => true];

    private const array TAGS = ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 9]];

    private RunningServer $server;

    private string $token;

    /** @var array<string, mixed> what was kept of each object, by its id */
    private array $copy = [];

    private ?string $last = null;

    /** @var list<string> why it had to begin again */
    private array $begunAgain = [];

    public function testACopyIsWhatTheStoreHasWhateverHappensMeanwhile(): void
    {
        // GIVEN
        $this->define('order', [self::NUMBER, self::TAGS]);
        $this->token = StoredAccess::in(self::getContainer())->token('copier', ['order' => ['classifications' => ['public' => 'show']]]);
        $this->server = new RunningServer();

        try {
            foreach (range(1, 20) as $number) {
                $this->write($this->connection, 'order', $number, \sprintf('{"number": %d}', $number));
            }

            $this->follow();

            // WHEN many write at once
            foreach (range(1, 4) as $round) {
                $this->writeAtOnce($round, 1, 24, '{"number": %d, "tags": ["a", "b"]}');
            }

            // THEN
            self::assertSame($this->stored(), $this->followed());
            self::assertSame([], $this->begunAgain);

            // WHEN the type is migrated
            $migrator = new Migrator($this->connection);
            $migrator->start(['name' => 'order', 'description' => 'A type.', 'fields' => array_map(self::described(...), [['name' => 'amount'] + self::NUMBER, self::TAGS])], [['rename' => ['from' => 'number', 'to' => 'amount']]]);

            foreach ($migrator->steps() as $progress) {
                self::assertNull($progress->failure);
                $this->follow();
            }

            $this->writeAtOnce(5, 1, 24, '{"amount": %d}');

            // THEN
            self::assertSame($this->stored(), $this->followed());
            self::assertSame(['changes.other_version'], $this->begunAgain);

            // WHEN the store is brought back to where it was before the last writes, and goes on beyond them
            $changes = $this->connection->fetchOne("SELECT last_change FROM types WHERE name = 'order'");
            $this->writeAtOnce(6, 31, 36, '{"amount": %d}');
            $this->followed();
            $this->connection->executeStatement('DELETE FROM data_order_v2 WHERE id >= ?', [self::id(31)]);
            $this->connection->executeStatement('DELETE FROM data_order_changes WHERE seq > ?', [$changes]);
            $this->connection->executeStatement('DELETE FROM data_order_objects WHERE id >= ?', [self::id(31)]);
            $this->connection->executeStatement("UPDATE types SET last_change = ? WHERE name = 'order'", [$changes]);
            new RestartChanges(new DbalStoreMarks($this->connection))();
            $this->writeAtOnce(7, 41, 52, '{"amount": %d}', false);

            // THEN
            self::assertSame($this->stored(), $this->followed());
            self::assertSame(['changes.other_version', 'changes.other_store'], $this->begunAgain);
        } finally {
            $this->server->stop();
        }
    }

    private function writeAtOnce(int $round, int $from, int $to, string $json, bool $followed = true): void
    {
        $writes = [];

        foreach (range($from, $to) as $number) {
            // Some are deleted, and written again in a later round.
            $writes[] = $number % 6 === $round % 6
                ? ['/objects/order/' . self::id($number), '', 'DELETE']
                : ['/objects/order/' . self::id($number), \sprintf($json, 100 * $round + $number)];
        }

        $statuses = $this->server->writeAtOnce($writes, $followed ? fn() => $this->follow(1) : static fn() => null);
        self::assertSame([], array_diff($statuses, [201, 204, 404, 410]));
    }

    /** @return array<string, mixed> the copy, when nothing new is left */
    private function followed(): array
    {
        $this->follow();
        ksort($this->copy);

        return $this->copy;
    }

    private function follow(int $requests = \PHP_INT_MAX): void
    {
        while ($requests-- > 0 && $this->last !== $this->newest()) {
            [$status, $page] = $this->ask(\sprintf('/changes/order?limit=7&select=*&after=%s', $this->last ?? 'latest'));

            if ($status === 409) {
                self::assertIsArray($page['errors']);
                self::assertIsArray($page['errors'][0]);
                self::assertIsString($page['errors'][0]['code']);
                $this->begunAgain[] = $page['errors'][0]['code'];
                $this->last = null;

                continue;
            }

            self::assertSame(200, $status);
            self::assertIsArray($page['changes']);

            if ($this->last === null) {
                $this->copy = $this->stored();
            }

            foreach ($page['changes'] as $change) {
                self::assertIsArray($change);
                self::assertIsString($change['id']);

                if (\array_key_exists('object', $change)) {
                    $this->copy[$change['id']] = $change['object'];
                }
            }

            $this->copy = array_filter($this->copy, static fn(mixed $object): bool => $object !== null);
            self::assertIsString($page['last']);
            $this->last = $page['last'];
        }
    }

    private function newest(): string
    {
        [, $page] = $this->ask('/changes');
        self::assertIsArray($page['types']);
        self::assertSame(['order'], array_column($page['types'], 'type'));
        $last = array_column($page['types'], 'last')[0];
        self::assertIsString($last);

        return $last;
    }

    /** @return array<string, mixed> every object as the list shows it */
    private function stored(): array
    {
        $stored = [];
        $cursor = '';

        do {
            [$status, $page] = $this->ask('/objects/order?limit=10&cursor=' . $cursor);
            self::assertSame(200, $status);
            self::assertIsArray($page['objects']);

            foreach ($page['objects'] as $object) {
                self::assertIsArray($object);
                self::assertIsString($object['id']);
                $stored[$object['id']] = $object;
            }

            $cursor = $page['next'];
        } while (\is_string($cursor));

        return $stored;
    }

    /** @return array{int, array<mixed>} */
    private function ask(string $address): array
    {
        [$status, $body] = $this->server->answer('GET', $address, token: $this->token);

        return [$status, (array) json_decode($body, true, flags: \JSON_THROW_ON_ERROR)];
    }
}
