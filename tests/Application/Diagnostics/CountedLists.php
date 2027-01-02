<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics;

use App\Application\Access\VisibleType;
use App\Application\Metrics\MeasuredList;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\PageSize;
use App\Application\Types\TypeNames;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Tests\Application\Access\Readers;

/** Lists of a type with the fields n1 to n28, and some others. */
final readonly class CountedLists
{
    public Type $type;

    public function __construct(string $id = '0195c1a2-7b3e-7f10-9c44-000000000001')
    {
        $field = ['classification' => 'public', 'description' => 'A field.'];
        $numbers = array_map(static fn(int $number): array => ['name' => 'n' . $number, 'kind' => 'integer', 'filterable' => true] + $field, range(1, 28));
        $this->type = Type::define(new TypeId($id), new TypeDefinitionParser()->parse(json_encode(['name' => 'contract', 'description' => 'A contract.', 'fields' => [
            ['name' => 'unit', 'kind' => 'text', 'max_length' => 50, 'required' => true, 'filterable' => true] + $field,
            ['name' => 'status', 'kind' => 'text', 'max_length' => 50, 'required' => true, 'filterable' => true] + $field,
            ['name' => 'note', 'kind' => 'text', 'max_length' => 50, 'searchable' => true] + $field,
            ['name' => 'ends_on', 'kind' => 'date', 'filterable' => true] + $field,
            ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 5, 'filterable' => true]] + $field,
            ...$numbers,
        ]], \JSON_THROW_ON_ERROR)), new \DateTimeImmutable('2027-01-01'));
    }

    public function query(string $filter = '', string $sort = '', string $profile = ''): ObjectQuery
    {
        $fields = $this->type->definition->fields;
        $rows = $profile === '' ? null : FilterParser::parse($profile, $fields);
        $field = LocatedField::find($fields, ltrim($sort, '-'));
        $rule = Readers::ofAll('contract')->ruleOf($this->type->definition->name) ?? throw new \LogicException('There is no rule.');

        return ObjectQuery::page(
            VisibleType::by($rule, $this->type, $rows, new TypeNames()) ?? throw new \LogicException('Nothing is shown.'),
            $fields,
            $filter === '' ? null : FilterParser::parse($filter, $fields),
            new ObjectSort($field instanceof LocatedField ? $field : null, str_starts_with($sort, '-')),
            new PageSize(20),
            null,
        );
    }

    public function list(string $filter = '', string $sort = '', float $seconds = 0.1): MeasuredList
    {
        return new MeasuredList($this->query($filter, $sort), $seconds);
    }
}
