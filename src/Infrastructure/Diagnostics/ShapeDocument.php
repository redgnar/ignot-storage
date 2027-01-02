<?php

declare(strict_types=1);

namespace App\Infrastructure\Diagnostics;

use App\Application\Diagnostics\Shape\AnyShape;
use App\Application\Diagnostics\Shape\ComparisonKind;
use App\Application\Diagnostics\Shape\ConditionShape;
use App\Application\Diagnostics\Shape\EntryShape;
use App\Application\Diagnostics\Shape\EveryShape;
use App\Application\Diagnostics\Shape\FieldShape;
use App\Application\Diagnostics\Shape\IdShape;
use App\Application\Diagnostics\Shape\ListShape;
use App\Domain\Types\Field\FieldPath;

/** A shape as it is stored, and back. */
final class ShapeDocument
{
    public static function write(ListShape $shape): string
    {
        return json_encode([
            'filter' => $shape->filter === null ? null : self::condition($shape->filter),
            'profile' => $shape->profile === null ? null : self::condition($shape->profile),
            'sort' => $shape->sort?->value,
            'descending' => $shape->descending,
        ], \JSON_THROW_ON_ERROR);
    }

    public static function read(string $json): ListShape
    {
        /** @var array{filter: array<mixed>|null, profile: array<mixed>|null, sort: string|null, descending: bool} $document */
        $document = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return new ListShape(
            $document['filter'] === null ? null : self::shape($document['filter']),
            $document['profile'] === null ? null : self::shape($document['profile']),
            $document['sort'] === null ? null : new FieldPath($document['sort']),
            $document['descending'],
        );
    }

    /** @return array<string, mixed> */
    private static function condition(ConditionShape $shape): array
    {
        return match (true) {
            $shape instanceof FieldShape => ['field' => $shape->field->value, 'is' => $shape->kind->value],
            $shape instanceof EveryShape => ['every' => array_map(self::condition(...), $shape->conditions)],
            $shape instanceof AnyShape => ['any' => array_map(self::condition(...), $shape->conditions)],
            $shape instanceof EntryShape => [$shape->some ? 'some' : 'none' => self::condition($shape->condition)],
            $shape instanceof IdShape => ['among_ids' => $shape->among],
            default => throw new \LogicException(\sprintf('"%s" cannot be stored.', $shape::class)),
        };
    }

    /** @param array<mixed> $document */
    private static function shape(array $document): ConditionShape
    {
        /** @var array{field: string, is: string}|array{every: list<array<mixed>>}|array{any: list<array<mixed>>}|array{among_ids: bool}|array{some: array<mixed>}|array{none: array<mixed>} $document */
        return match (true) {
            isset($document['field']) => new FieldShape(new FieldPath($document['field']), ComparisonKind::from($document['is'])),
            isset($document['every']) => new EveryShape(...array_map(self::shape(...), $document['every'])),
            isset($document['any']) => new AnyShape(...array_map(self::shape(...), $document['any'])),
            isset($document['among_ids']) => new IdShape($document['among_ids']),
            isset($document['some']) => new EntryShape(true, self::shape($document['some'])),
            default => new EntryShape(false, self::shape($document['none'])),
        };
    }
}
