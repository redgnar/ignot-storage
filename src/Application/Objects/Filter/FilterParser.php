<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Application\Objects\Exception\ListNotValid;
use App\Application\Objects\ListFinding;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Value\BooleanValue;
use App\Domain\Types\Value\FieldValue;
use Ingot\Error\MappingFailed;
use Ingot\Source;
use Ingot\Tree\JsonNode;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\Node\ArrayNode;
use Symfony\Component\ExpressionLanguage\Node\BinaryNode;
use Symfony\Component\ExpressionLanguage\Node\ConstantNode;
use Symfony\Component\ExpressionLanguage\Node\NameNode;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\Node\UnaryNode;
use Symfony\Component\ExpressionLanguage\Parser;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/** Turns an expression into a filter without "not": the opposite of a condition is one of its own. */
final class FilterParser
{
    public const int MAX_LENGTH = 4000;

    public const int MAX_COMPARISONS = 100;

    /** @var list<ListFinding> */
    private array $findings = [];

    private int $comparisons = 0;

    private function __construct(private readonly Fields $fields) {}

    /** @throws ListNotValid with everything that is wrong */
    public static function parse(string $expression, Fields $fields): ObjectFilter
    {
        $parser = new self($fields);
        $filter = $parser->expression($expression);

        return $filter !== null && $parser->findings === [] ? $filter : throw new ListNotValid(...$parser->findings);
    }

    private function expression(string $expression): ?ObjectFilter
    {
        if (mb_strlen($expression) > self::MAX_LENGTH) {
            return $this->refuse('query.not_valid', \sprintf('A filter has at most %d characters.', self::MAX_LENGTH));
        }

        // The lexer would take "\u017c" for "u017c", and a backslash means nothing outside a text.
        preg_match_all('/\\\\(.?)/s', $expression, $escapes);

        if (array_diff($escapes[1], ['\\', '\'', '"', '/', 'b', 'f', 'n', 'r', 't']) !== []) {
            return $this->refuse('query.not_valid', 'In a text, "\\" comes before a quote, another "\\", or one of the letters b, f, n, r, t. Any other character is written as it is.');
        }

        try {
            $tree = new Parser([])->parse(new Lexer()->tokenize($expression), [], Parser::IGNORE_UNKNOWN_VARIABLES | Parser::IGNORE_UNKNOWN_FUNCTIONS);
        } catch (SyntaxError $error) {
            return $this->refuse('query.not_valid', $error->getMessage());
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

        if ($node instanceof NameNode) {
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
    private function answer(NameNode $node, bool $opposite): ?ObjectFilter
    {
        $field = $this->field($node);

        if ($field === null) {
            return null;
        }

        return $field instanceof BooleanField
            ? $this->compare($field, ComparisonOperator::Equal, new BooleanValue(true), $opposite)
            : $this->refuse('query.not_allowed', \sprintf('The field "%s" is not a boolean, so it has to be compared with a value.', $field->name->value));
    }

    private function comparison(Node $left, ?ComparisonOperator $operator, Node $right, bool $opposite): ?ObjectFilter
    {
        if ($operator === null) {
            return $this->notAllowed();
        }

        $field = $this->field($left);

        if ($field === null) {
            return null;
        }

        if ($right instanceof ConstantNode && $right->attributes['value'] === null) {
            ++$this->comparisons;

            return match ($operator) {
                ComparisonOperator::Equal => new FieldPresence($field, $opposite),
                ComparisonOperator::NotEqual => new FieldPresence($field, !$opposite),
                default => $this->refuse('query.not_allowed', 'Only "==" and "!=" compare with null.'),
            };
        }

        $value = $this->value($field, $right);

        return $value === null ? null : $this->compare($field, $operator, $value, $opposite);
    }

    private function compare(Field $field, ComparisonOperator $operator, FieldValue $value, bool $opposite): ObjectFilter
    {
        ++$this->comparisons;
        $comparison = new FieldComparison($field, $opposite ? $operator->opposite() : $operator, $value);

        return $opposite === ($operator === ComparisonOperator::NotEqual) ? $comparison : self::orWithoutValue($field, $comparison);
    }

    private function among(Node $left, Node $right, bool $opposite): ?ObjectFilter
    {
        $field = $this->field($left);

        if ($field === null) {
            return null;
        }

        // Keys and values take turns, and a list numbers its keys.
        $list = $right instanceof ArrayNode ? array_chunk(array_filter($right->nodes, static fn(mixed $child): bool => $child instanceof Node), 2) : [];
        $keys = array_map(static fn(array $pair): mixed => $pair[0]->attributes['value'] ?? null, $list);

        if ($list === [] || $keys !== array_keys($list)) {
            return $this->refuse('query.not_allowed', 'After "in" comes a list of at least one value, such as [1, 2].');
        }

        $comparisons = [];

        foreach ($list as [, $element]) {
            $value = $this->value($field, $element);
            ++$this->comparisons;

            if ($value !== null) {
                $comparisons[] = new FieldComparison($field, $opposite ? ComparisonOperator::NotEqual : ComparisonOperator::Equal, $value);
            }
        }

        if ($comparisons === []) {
            return null;
        }

        return $opposite ? self::orWithoutValue($field, new EveryFilter(...$comparisons)) : new AnyFilter(...$comparisons);
    }

    private static function orWithoutValue(Field $field, ObjectFilter $filter): ObjectFilter
    {
        return $field->required ? $filter : new AnyFilter($filter, new FieldPresence($field, false));
    }

    private function field(Node $node): ?Field
    {
        $name = $node->attributes['name'] ?? null;

        if (!$node instanceof NameNode || !\is_string($name)) {
            return $this->refuse('query.not_allowed', 'A comparison has the name of a field on its left. After "not" it needs parentheses.');
        }

        foreach ($this->fields as $field) {
            if ($field->name->value === $name) {
                return $field->filterable ? $field : $this->refuse('query.not_filterable', \sprintf('The field "%s" is not filterable.', $name));
            }
        }

        return $this->refuse('query.unknown_field', \sprintf('The type has no field "%s".', $name));
    }

    private function value(Field $field, Node $node): ?FieldValue
    {
        $sign = 1;

        if ($node instanceof UnaryNode && \in_array($node->attributes['operator'], ['-', '+'], true)) {
            $sign = $node->attributes['operator'] === '-' ? -1 : 1;
            $node = self::child($node, 'node');
            $signed = true;
        }

        $value = $node->attributes['value'] ?? null;

        if (!$node instanceof ConstantNode || $value === null || (isset($signed) && !\is_int($value) && !\is_float($value))) {
            return $this->refuse('query.not_allowed', \sprintf('The field "%s" is compared with something that is not a value.', $field->name->value));
        }

        if (\is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            return $this->refuse('query.not_valid', \sprintf('The value for the field "%s" is not UTF-8.', $field->name->value));
        }

        try {
            return $field->read(JsonNode::of(Source::array([\is_int($value) || \is_float($value) ? $sign * $value : $value]))->get('/0'));
        } catch (ValueNotValid $refusal) {
            $why = $refusal->getMessage();
        } catch (MappingFailed $refusal) {
            $why = $refusal->report()->errors[0]->message;
        }

        return $this->refuse('query.not_valid', \sprintf('The field "%s" cannot have this value. %s', $field->name->value, $why));
    }

    private function notAllowed(): null
    {
        return $this->refuse('query.not_allowed', 'A filter is made of comparisons (==, !=, <, <=, >, >=, in, not in), joined with "and", "or" and "not".');
    }

    private function refuse(string $code, string $message): null
    {
        $this->findings[] = new ListFinding('filter', $code, $message);

        return null;
    }

    private static function child(Node $node, string $name): Node
    {
        $child = $node->nodes[$name];
        \assert($child instanceof Node);

        return $child;
    }
}
