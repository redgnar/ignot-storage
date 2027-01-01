<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\MeasuredRequest;
use App\Application\Metrics\MeasuredWrite;
use App\Application\Metrics\MigrationMeasure;
use App\Application\Metrics\Port\Metrics;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\TypeName;
use Spiral\Goridge\Frame;

/** Names the metrics as .rr.yaml declares them, with the values of their labels in the same order. */
final readonly class RoadRunnerMetrics implements Metrics
{
    private const array OPEN = [MigrationState::Waiting, MigrationState::Copying, MigrationState::Completing, MigrationState::Blocked];

    public function __construct(private OneWayConnection $connection) {}

    public function request(MeasuredRequest $request): void
    {
        $type = $request->type->value ?? '';
        $labels = [$request->route->value, $type];
        $messages = [self::message('Observe', 'storage_request_duration_seconds', $request->seconds, [...$labels, (string) $request->status])];

        if ($request->queries > 0) {
            $messages[] = self::message('Add', 'storage_database_seconds_total', $request->secondsInDatabase, $labels);
            $messages[] = self::message('Add', 'storage_database_queries_total', $request->queries, $labels);
        }

        if ($request->objects !== null) {
            $messages[] = self::message('Observe', 'storage_request_objects', $request->objects, $labels);
        }

        $this->send(...$messages, ...($request->write === null ? [] : self::write($request->write, $type)));
    }

    public function migration(MigrationMeasure $migration): void
    {
        $type = $migration->type->value;
        $messages = [];

        foreach (['left' => $migration->left(), 'copied' => $migration->copied(), 'failed' => $migration->failed()] as $progress => $objects) {
            $messages[] = self::message('Set', 'storage_migration_objects', $objects, [$type, $progress]);
        }

        foreach (self::OPEN as $state) {
            $messages[] = self::message('Set', 'storage_migration_state', $migration->state === $state ? 1 : 0, [$type, $state->value]);
        }

        $this->send(...$messages);
    }

    public function filesToRemove(TypeName $type, int $files): void
    {
        $this->send(self::message('Set', 'storage_files_to_remove', $files, [$type->value]));
    }

    public function upkeepMeasured(\DateTimeImmutable $at): void
    {
        $this->send(self::message('Set', 'storage_upkeep_measured_timestamp_seconds', $at->getTimestamp(), []));
    }

    /** @return list<string> */
    private static function write(MeasuredWrite $write, string $type): array
    {
        $messages = [self::message('Observe', 'storage_write_lock_seconds', $write->secondsAtLocks, [$type])];

        foreach (['storage_write_repeats_total' => $write->repeats, 'storage_writes_abandoned_total' => $write->abandoned] as $name => $times) {
            if ($times > 0) {
                $messages[] = self::message('Add', $name, $times, [$type]);
            }
        }

        return $messages;
    }

    /** @param list<string> $labels */
    private static function message(string $method, string $name, float|int $value, array $labels): string
    {
        $method = 'metrics.' . $method;

        // The number is for finding the answer, and nobody looks for one.
        return Frame::packFrame(new Frame($method . json_encode(['name' => $name, 'value' => $value, 'labels' => $labels], \JSON_THROW_ON_ERROR), [1, \strlen($method)], Frame::CODEC_JSON));
    }

    private function send(string ...$messages): void
    {
        $this->connection->send(implode('', $messages));
    }
}
