<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\Filter\ObjectFilter;
use App\Application\PageSize;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;

/** What was asked of a list, as it was written. An empty text asks for nothing. */
final readonly class ListParameters
{
    public function __construct(
        private string $fields,
        private string $filter,
        private string $sort,
        private string $cursor,
        public PageSize $size,
    ) {}

    /** @throws QueryNotValid with everything that is wrong */
    public function against(Fields $fields): ListRequest
    {
        $findings = [];
        $shown = $this->shown($fields, $findings);
        $filter = $this->filter($fields, $findings);
        $sort = $this->sort($fields, $findings);
        $after = $sort === null ? null : $this->after($sort, $findings);

        return $findings === [] && $sort !== null
            ? new ListRequest(new Fields(...array_values($shown)), $filter, $sort, $after)
            : throw new QueryNotValid(...$findings);
    }

    /**
     * @param list<QueryFinding> $findings
     *
     * @return array<array-key, Field>
     */
    private function shown(Fields $fields, array &$findings): array
    {
        $shown = [];
        $names = $this->fields === '' ? [] : explode(',', $this->fields, Fields::MAX + 1);

        if (\count($names) > Fields::MAX) {
            $findings[] = new QueryFinding('fields', 'query.not_valid', \sprintf('At most %d fields can be named.', Fields::MAX));

            return [];
        }

        foreach ($names as $name) {
            $field = self::find($fields, $name);

            if ($field === null) {
                $findings[] = new QueryFinding('fields', 'query.unknown_field', self::unknown($name));
            } else {
                $shown[$name] = $field;
            }
        }

        return $this->fields === '' ? iterator_to_array($fields) : $shown;
    }

    /** @param list<QueryFinding> $findings */
    private function filter(Fields $fields, array &$findings): ?ObjectFilter
    {
        try {
            return $this->filter === '' ? null : FilterParser::parse($this->filter, $fields);
        } catch (QueryNotValid $refusal) {
            array_push($findings, ...$refusal->findings);

            return null;
        }
    }

    /** @param list<QueryFinding> $findings */
    private function sort(Fields $fields, array &$findings): ?ObjectSort
    {
        $descending = str_starts_with($this->sort, '-');
        $name = $descending ? substr($this->sort, 1) : $this->sort;

        if ($name === 'id' || $this->sort === '') {
            return new ObjectSort(null, $descending);
        }

        $field = LocatedField::find($fields, $name);

        if ($field === null) {
            $findings[] = new QueryFinding('sort', 'query.unknown_field', self::unknown($name));

            return null;
        }

        if ($field instanceof StructureField || $field instanceof ListField) {
            $findings[] = new QueryFinding('sort', 'query.not_sortable', $field instanceof ListField ? \sprintf('"%s" is a list, and objects cannot be sorted by one.', $name) : LocatedField::refusalOf($field));

            return null;
        }

        try {
            return new ObjectSort($field, $descending);
        } catch (ValueNotValid $refusal) {
            $findings[] = new QueryFinding('sort', 'query.not_sortable', $refusal->getMessage());

            return null;
        }
    }

    /** @param list<QueryFinding> $findings */
    private function after(ObjectSort $sort, array &$findings): ?PagePosition
    {
        try {
            return $this->cursor === '' ? null : PageCursor::read($this->cursor, $sort);
        } catch (ValueNotValid $refusal) {
            $findings[] = new QueryFinding('cursor', 'query.not_valid', $refusal->getMessage());

            return null;
        }
    }

    private static function find(Fields $fields, string $name): ?Field
    {
        foreach ($fields as $field) {
            if ($field->name->value === $name) {
                return $field;
            }
        }

        return null;
    }

    private static function unknown(string $name): string
    {
        return \sprintf('The type has no field "%s".', $name);
    }
}
