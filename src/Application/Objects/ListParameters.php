<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\Selection\Selection;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\PageSize;
use App\Application\Types\TypeNames;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\MajorVersion;

/** What was asked of a list, as it was written. An empty text asks for nothing. */
final readonly class ListParameters
{
    public function __construct(
        private string $select,
        private string $filter,
        private string $sort,
        private string $cursor,
        public PageSize $size,
    ) {}

    /**
     * @throws QueryNotValid with everything that is wrong
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function against(Reader $reader, VisibleType $type, SelectionParser $selections): ListRequest
    {
        $findings = [];
        $fields = $type->type->definition->fields;
        $shown = $this->shown($reader, $type, $selections, $findings);
        $filter = $this->filter($fields, $type->known, $findings);
        $sort = $this->sort($fields, $findings);
        $after = $sort === null ? null : $this->after($sort, $type->type->version->major, $findings);

        return $findings === [] && $shown !== null && $sort !== null
            ? new ListRequest($shown, $filter, $sort, $after)
            : throw new QueryNotValid(...$findings);
    }

    /** @param list<QueryFinding> $findings */
    private function shown(Reader $reader, VisibleType $type, SelectionParser $selections, array &$findings): ?Selection
    {
        try {
            return $selections->parse($reader, $this->select, $type);
        } catch (QueryNotValid $refusal) {
            array_push($findings, ...$refusal->findings);

            return null;
        }
    }

    /** @param list<QueryFinding> $findings */
    private function filter(Fields $fields, ?TypeNames $known, array &$findings): ?ObjectFilter
    {
        try {
            return $this->filter === '' ? null : FilterParser::parse($this->filter, $fields, $known);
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
    private function after(ObjectSort $sort, MajorVersion $major, array &$findings): ?PagePosition
    {
        try {
            return $this->cursor === '' ? null : PageCursor::read($this->cursor, $sort, $major);
        } catch (ValueNotValid $refusal) {
            $findings[] = new QueryFinding('cursor', 'query.not_valid', $refusal->getMessage());

            return null;
        }
    }

    private static function unknown(string $name): string
    {
        return \sprintf('The type has no field "%s".', $name);
    }
}
