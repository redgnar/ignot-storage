<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Application\Migrations\FailedObject;
use App\Domain\Migrations\Migration;
use App\UserInterface\Http\Objects\ObjectJson;
use Ingot\Error\MappingError;

/** The one place that gives a migration and what it found their shape in JSON. */
final readonly class MigrationJson
{
    /** @return array<string, mixed> */
    public static function of(Migration $migration): array
    {
        return [
            'id' => $migration->id->value,
            'state' => $migration->state->value,
            'from' => $migration->from->toString(),
            'to' => $migration->from->nextMajor()->toString(),
            'created_at' => ObjectJson::moment($migration->created),
            'ended_at' => $migration->ended === null ? null : ObjectJson::moment($migration->ended),
            'objects' => $migration->total,
            'copied' => $migration->copied,
            'failed' => $migration->failed,
            'emptied' => self::emptied($migration->emptied),
            'obstacle' => $migration->obstacle ?? $migration->trouble,
        ];
    }

    /**
     * @param iterable<string, int> $fields
     *
     * @return list<array{field: string, objects: int}>
     */
    public static function emptied(iterable $fields): array
    {
        $emptied = [];

        foreach ($fields as $field => $objects) {
            $emptied[] = ['field' => $field, 'objects' => $objects];
        }

        return $emptied;
    }

    /**
     * @param iterable<FailedObject> $objects
     *
     * @return list<array<string, mixed>>
     */
    public static function failedObjects(iterable $objects): array
    {
        $failed = [];

        foreach ($objects as $object) {
            $failed[] = [
                'id' => $object->id->value,
                'errors' => array_map(static fn(MappingError $error): array => ['pointer' => $error->pointer->toString(), 'code' => $error->code, 'message' => $error->message], $object->findings->errors),
            ];
        }

        return $failed;
    }
}
