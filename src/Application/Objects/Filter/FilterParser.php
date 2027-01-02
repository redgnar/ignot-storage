<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Application\Expressions\Exception\ExpressionNotReadable;
use App\Application\Expressions\ExpressionTree;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\LocatedField;
use App\Application\Objects\QueryFinding;
use App\Application\Types\TypeNames;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Field\TextMinLength;
use App\Domain\Types\Value\BooleanValue;
use App\Domain\Types\Value\FoldedText;
use App\Domain\Types\Value\ReferenceValue;
use App\Domain\Types\Value\SimpleValue;
use App\Domain\Types\Value\TextValue;
use Symfony\Component\ExpressionLanguage\Node\ArrayNode;
use Symfony\Component\ExpressionLanguage\Node\BinaryNode;
use Symfony\Component\ExpressionLanguage\Node\ConstantNode;
use Symfony\Component\ExpressionLanguage\Node\GetAttrNode;
use Symfony\Component\ExpressionLanguage\Node\NameNode;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\Node\UnaryNode;

/** Turns an expression into a filter without "not": the opposite of a condition is one of its own. */
final class FilterParser
{
    /** No type can have a field of this name. */
    public const string ID = 'id';

    public const int MAX_LENGTH = 4000;

    public const int MAX_COMPARISONS = 100;

    /** @var list<QueryFinding> */
    private array $findings = [];

    private int $comparisons = 0;

    /** @var list<ParameterUse> */
    private array $parameters = [];

    /** @var list<FieldPath> */
    private array $named = [];

    /**
     * @param TypeNames|null $known the types whose names can be used and said, null for all of them
     * @param bool $inProfile whether a field can be compared with a parameter, such as "given.unit"
     * @param GivenValues|null $values of the parameters, null when they are given later
     */
    private function __construct(private readonly Fields $fields, private readonly ?TypeNames $known = null, private readonly bool $inProfile = false, private readonly ?GivenValues $values = null) {}

    /**
     * @param TypeNames|null $known as whoever sent it knows them
     *
     * @throws QueryNotValid with everything that is wrong
     */
    public static function parse(string $expression, Fields $fields, ?TypeNames $known = null): ObjectFilter
    {
        return new self($fields, $known)->filter($expression);
    }

    /**
     * The filter of a profile with the values of a token.
     *
     * @throws QueryNotValid when it does not fit the fields
     * @throws ValueNotValid when a value is missing, or a field it is compared with cannot have it
     */
    public static function filled(string $expression, Fields $fields, GivenValues $values): ObjectFilter
    {
        return new self($fields, inProfile: true, values: $values)->filter($expression);
    }

    /**
     * Checks the filter of a profile.
     *
     * @return ParameterUses the comparisons whose value comes with a token
     *
     * @throws QueryNotValid with everything that is wrong
     */
    public static function parameters(string $expression, Fields $fields): ParameterUses
    {
        $parser = new self($fields, inProfile: true);
        $parser->expression($expression);

        return $parser->findings === [] ? new ParameterUses(...$parser->parameters) : throw new QueryNotValid(...$parser->findings);
    }

    /**
     * Whether the filter of a profile names a field that meets a condition.
     *
     * @param \Closure(FieldPath): bool $isMeant
     *
     * @throws QueryNotValid with everything that is wrong
     */
    public static function names(string $expression, Fields $fields, \Closure $isMeant): bool
    {
        $parser = new self($fields, inProfile: true);
        $parser->expression($expression);

        return $parser->findings === [] ? array_any($parser->named, $isMeant) : throw new QueryNotValid(...$parser->findings);
    }

    /** @throws ValueNotValid */
    public static function id(mixed $json): ObjectId
    {
        return new ObjectId(\is_string($json) ? $json : '');
    }

    /** @throws QueryNotValid */
    private function filter(string $expression): ObjectFilter
    {
        $filter = $this->expression($expression);

        return $filter !== null && $this->findings === [] ? $filter : throw new QueryNotValid(...$this->findings);
    }

    private function expression(string $expression): ?ObjectFilter
    {
        if (mb_strlen($expression) > self::MAX_LENGTH) {
            return $this->refuse('query.not_valid', \sprintf('A filter has at most %d characters.', self::MAX_LENGTH));
        }

        try {
            $tree = ExpressionTree::of($expression);
        } catch (ExpressionNotReadable $refusal) {
            return $this->refuse('query.not_valid', $refusal->getMessage());
        }

        $filter = $this->condition($tree, false);

        return $this->comparisons > self::MAX_COMPARISONS
            ? $this->refuse('query.not_valid', \sprintf('A filter has at most %d comparisons. Every value of a list is one.', self::MAX_COMPARISONS))
            : $filter;
    }

    private function condition(Node $node, bool $opposite): ?ObjectFilter
    {
        $operator = $node->attributes['operator'] ?? null;

        if ($node instanceof UnaryNode && ($operator === 'not' || $operator === '!')) {
            return $this->condition(self::child($node, 'node'), !$opposite);
        }

        if (self::path($node) !== null) {
            return $this->answer($node, $opposite);
        }

        if (!$node instanceof BinaryNode || !\is_string($operator)) {
            return $this->notAllowed();
        }

        $left = self::child($node, 'left');
        $right = self::child($node, 'right');

        return match ($operator) {
            'and', '&&' => $this->both($left, $right, $opposite, !$opposite),
            'or', '||' => $this->both($left, $right, $opposite, $opposite),
            'in' => $this->among($left, $right, $opposite),
            'not in' => $this->among($left, $right, !$opposite),
            'contains' => $this->search($left, $right, $opposite),
            default => $this->comparison($left, ComparisonOperator::tryFrom($operator), $right, $opposite),
        };
    }

    private function both(Node $left, Node $right, bool $opposite, bool $every): ?ObjectFilter
    {
        $first = $this->condition($left, $opposite);
        $second = $this->condition($right, $opposite);

        if ($first === null || $second === null) {
            return null;
        }

        return $every ? new EveryFilter($first, $second) : new AnyFilter($first, $second);
    }

    /** The name of a field on its own. */
    private function answer(Node $node, bool $opposite): ?ObjectFilter
    {
        $field = $this->field($node);

        if ($field === null) {
            return null;
        }

        ++$this->comparisons;

        return $field->field instanceof BooleanField
            ? $this->compare($field, ComparisonOperator::Equal, new BooleanValue(true), $opposite)
            : $this->refuse('query.not_allowed', \sprintf('The field "%s" is not a boolean, so it has to be compared with a value.', $field->path()));
    }

    private function comparison(Node $left, ?ComparisonOperator $operator, Node $right, bool $opposite): ?ObjectFilter
    {
        if ($operator === null) {
            return $this->notAllowed();
        }

        if (self::path($left) === self::ID && ($operator === ComparisonOperator::Equal || $operator === ComparisonOperator::NotEqual)) {
            return $this->ids([$right], $opposite === ($operator === ComparisonOperator::NotEqual));
        }

        $field = $this->field($left);

        if ($field === null) {
            return null;
        }

        ++$this->comparisons;

        if ($right instanceof ConstantNode && $right->attributes['value'] === null) {
            return match ($operator) {
                ComparisonOperator::Equal => self::presence($field, $opposite),
                ComparisonOperator::NotEqual => self::presence($field, !$opposite),
                default => $this->refuse('query.not_allowed', 'Only "==" and "!=" compare with null.'),
            };
        }

        $value = $this->value($field, $right);

        return $value === null ? null : $this->compare($field, $operator, $value, $opposite);
    }

    private function compare(LocatedField $field, ComparisonOperator $operator, SimpleValue $value, bool $opposite): ObjectFilter
    {
        if ($field->part instanceof ListField) {
            // "!=" is the opposite of "==" for the whole list, not for one entry.
            $differs = $operator === ComparisonOperator::NotEqual;

            return new EntryFilter($field->part, new FieldComparison($field, $differs ? ComparisonOperator::Equal : $operator, $value), $opposite === $differs);
        }

        $comparison = new FieldComparison($field, $opposite ? $operator->opposite() : $operator, $value);

        return $opposite === ($operator === ComparisonOperator::NotEqual) ? $comparison : self::orWithoutValue($field, $comparison);
    }

    private function among(Node $left, Node $right, bool $opposite): ?ObjectFilter
    {
        $isId = self::path($left) === self::ID;
        $field = $isId ? null : $this->field($left);

        if (!$isId && $field === null) {
            return null;
        }

        // Keys and values take turns, and a list numbers its keys.
        $elements = $right instanceof ArrayNode ? array_chunk(array_filter($right->nodes, static fn(mixed $child): bool => $child instanceof Node), 2) : [];
        $keys = array_map(static fn(array $pair): mixed => $pair[0]->attributes['value'] ?? null, $elements);

        if ($elements === [] || $keys !== array_keys($elements)) {
            return $this->refuse('query.not_allowed', 'After "in" comes a list of at least one value, such as [1, 2].');
        }

        if ($field === null) {
            return $this->ids(array_column($elements, 1), !$opposite);
        }

        $comparisons = [];
        $list = $field->part instanceof ListField ? $field->part : null;

        foreach ($elements as [, $element]) {
            $value = $this->value($field, $element);
            ++$this->comparisons;

            if ($value !== null) {
                $comparisons[] = new FieldComparison($field, $opposite && $list === null ? ComparisonOperator::NotEqual : ComparisonOperator::Equal, $value);
            }
        }

        if ($comparisons === []) {
            return null;
        }

        return match (true) {
            $list !== null => new EntryFilter($list, new AnyFilter(...$comparisons), !$opposite),
            $opposite => self::orWithoutValue($field, new EveryFilter(...$comparisons)),
            default => new AnyFilter(...$comparisons),
        };
    }

    /**
     * @param list<Node> $nodes
     * @param bool $among whether an object is one of them, or none
     */
    private function ids(array $nodes, bool $among): ?ObjectFilter
    {
        $ids = [];

        foreach ($nodes as $node) {
            ++$this->comparisons;
            $parameter = $this->parameter($node);

            if ($parameter !== null) {
                $value = $this->given(null, $parameter);

                if ($value === null) {
                    continue;
                }
            } else {
                $value = $node instanceof ConstantNode ? $node->attributes['value'] : null;
            }

            try {
                $ids[] = self::id($value);
            } catch (ValueNotValid $refusal) {
                if ($parameter !== null) {
                    throw $refusal;
                }

                $this->refuse('query.not_valid', \sprintf('"%s" cannot have this value. %s', self::ID, $refusal->getMessage()));
            }
        }

        return $ids === [] ? null : new IdFilter(new ObjectIds(...$ids), $among);
    }

    private function search(Node $left, Node $right, bool $opposite): ?ObjectFilter
    {
        $field = $this->field($left, true);

        if ($field === null) {
            return null;
        }

        ++$this->comparisons;
        $text = $right instanceof ConstantNode ? $right->attributes['value'] : null;

        if (!\is_string($text)) {
            return $this->refuse('query.not_allowed', 'After "contains" comes a text in quotes.');
        }

        if (!mb_check_encoding($text, 'UTF-8')) {
            return $this->refuse('query.not_valid', \sprintf('The value for the field "%s" is not UTF-8.', $field->path()));
        }

        try {
            $part = new FoldedText(new TextValue($text, new TextMinLength(), new TextMaxLength(TextMaxLength::MAX_SEARCHABLE)));
        } catch (ValueNotValid $refusal) {
            return $this->refuse('query.not_valid', \sprintf('The field "%s" cannot contain this. %s', $field->path(), $refusal->getMessage()));
        }

        if ($part->value === '') {
            return $this->refuse('query.not_valid', 'After "contains" comes a text of at least one character. An accent alone is none.');
        }

        return $field->part instanceof ListField
            ? new EntryFilter($field->part, new TextSearch($field, $part, true), !$opposite)
            : new TextSearch($field, $part, !$opposite);
    }

    private static function presence(LocatedField $field, bool $present): ObjectFilter
    {
        return $field->part instanceof ListField ? new EntryFilter($field->part, new FieldPresence($field, true), $present) : new FieldPresence($field, $present);
    }

    private static function orWithoutValue(LocatedField $field, ObjectFilter $filter): ObjectFilter
    {
        return $field->isRequired() ? $filter : new AnyFilter($filter, new FieldPresence($field, false));
    }

    /** @param bool $toSearch whether a part of its text is looked for, and not a value */
    private function field(Node $node, bool $toSearch = false): ?LocatedField
    {
        $path = self::path($node);

        if ($path === null) {
            return $this->refuse('query.not_allowed', 'A comparison has the name of a field on its left. After "not" it needs parentheses.');
        }

        if ($path === self::ID) {
            return $this->refuse('query.not_allowed', 'The id of an object can be compared with ==, !=, in and not in only.');
        }

        $field = LocatedField::find($this->fields, $path);

        if ($field !== null) {
            $this->named[] = new FieldPath($path);
        }

        return match (true) {
            $field === null => $this->refuse('query.unknown_field', \sprintf('The type has no field "%s".', $path)),
            $field instanceof StructureField, $field instanceof ListField => $this->refuse($toSearch ? 'query.not_searchable' : 'query.not_filterable', LocatedField::refusalOf($field)),
            $toSearch => $field->field instanceof TextField && $field->field->searchable ? $field : $this->refuse('query.not_searchable', \sprintf('The field "%s" is not searchable.', $path)),
            !$field->field->filterable => $this->refuse('query.not_filterable', \sprintf('The field "%s" is not filterable.', $path)),
            default => $field,
        };
    }

    /** @return string|null null when it is not the name of a field */
    private static function path(Node $node): ?string
    {
        $name = $node->attributes['name'] ?? null;

        if ($node instanceof NameNode) {
            return \is_string($name) ? $name : null;
        }

        if (!$node instanceof GetAttrNode || $node->attributes['type'] !== GetAttrNode::PROPERTY_CALL) {
            return null;
        }

        $structure = self::child($node, 'node');
        $field = self::child($node, 'attribute');
        $name = $field->attributes['value'] ?? null;

        return $structure instanceof NameNode && $field instanceof ConstantNode && !$field->isNullSafe && \is_string($name)
            ? self::path($structure) . '.' . $name
            : null;
    }

    /** @return SimpleValue|null null also for one that is given later, and then nothing is refused */
    private function value(LocatedField $field, Node $node): ?SimpleValue
    {
        $parameter = $this->parameter($node);

        if ($parameter !== null) {
            $given = $this->given($field, $parameter);

            return $given === null ? null : $field->read($given);
        }

        $sign = 1;

        if ($node instanceof UnaryNode && \in_array($node->attributes['operator'], ['-', '+'], true)) {
            $sign = $node->attributes['operator'] === '-' ? -1 : 1;
            $node = self::child($node, 'node');
            $signed = true;
        }

        $value = $node->attributes['value'] ?? null;

        if (!$node instanceof ConstantNode || $value === null || (isset($signed) && !\is_int($value) && !\is_float($value))) {
            return $this->refuse('query.not_allowed', \sprintf('The field "%s" is compared with something that is not a value.', $field->path()));
        }

        if (\is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            return $this->refuse('query.not_valid', \sprintf('The value for the field "%s" is not UTF-8.', $field->path()));
        }

        try {
            // Taking an address, or saying what a right one is, would confirm the name of a type that is not known.
            return $field->field instanceof ReferenceField && $this->known?->has($field->field->to) === false
                ? new ReferenceValue(new ObjectId(\is_string($value) ? $value : ''))
                : $field->read(\is_int($value) || \is_float($value) ? $sign * $value : $value);
        } catch (ValueNotValid $refusal) {
            return $this->refuse('query.not_valid', \sprintf('The field "%s" cannot have this value. %s', $field->path(), $refusal->getMessage()));
        }
    }

    /** @return string|null its name as it is written, null when the value is written in the filter */
    private function parameter(Node $node): ?string
    {
        $path = $this->inProfile ? self::path($node) : null;

        return $path !== null && str_starts_with($path, 'given.') ? substr($path, 6) : null;
    }

    /**
     * @param LocatedField|null $field that it is compared with, null for the id
     *
     * @return mixed null when it is given later, or its name is refused
     *
     * @throws ValueNotValid when it has no value
     */
    private function given(?LocatedField $field, string $name): mixed
    {
        try {
            $parameter = new ParameterName($name);
        } catch (NameNotValid $refusal) {
            return $this->refuse('query.not_valid', $refusal->getMessage());
        }

        $this->parameters[] = new ParameterUse($parameter, $field);

        return $this->values === null ? null : $this->values->of($parameter)->value ?? throw new ValueNotValid(\sprintf('The parameter "%s" has no value.', $name));
    }

    private function notAllowed(): null
    {
        return $this->refuse('query.not_allowed', 'A filter is made of comparisons (==, !=, <, <=, >, >=, in, not in, contains), joined with "and", "or" and "not".');
    }

    private function refuse(string $code, string $message): null
    {
        $this->findings[] = new QueryFinding('filter', $code, $message);

        return null;
    }

    private static function child(Node $node, string $name): Node
    {
        $child = $node->nodes[$name];
        \assert($child instanceof Node);

        return $child;
    }
}
