<?php

declare(strict_types=1);

namespace App\Application\Migrations\Formula;

use App\Application\Expressions\Exception\ExpressionNotReadable;
use App\Application\Expressions\ExpressionTree;
use App\Domain\Migrations\Exception\FormulaNotValid;
use App\Domain\Migrations\FormerValues;
use App\Domain\Migrations\Formula;
use App\Domain\Migrations\FormulaText;
use App\Domain\Types\Change\PlacedField;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Value\DateTimeValue;
use App\Domain\Types\Value\DateValue;
use App\Domain\Types\Value\DecimalValue;
use App\Domain\Types\Value\SimpleValue;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
use Symfony\Component\ExpressionLanguage\Node\BinaryNode;
use Symfony\Component\ExpressionLanguage\Node\ConditionalNode;
use Symfony\Component\ExpressionLanguage\Node\ConstantNode;
use Symfony\Component\ExpressionLanguage\Node\FunctionNode;
use Symfony\Component\ExpressionLanguage\Node\GetAttrNode;
use Symfony\Component\ExpressionLanguage\Node\NameNode;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\Node\NullCoalesceNode;
use Symfony\Component\ExpressionLanguage\Node\UnaryNode;

/** Takes the nodes of an expression that a formula can have, and finds out what kind of value each makes. */
final class FormulaCheck
{
    /** A part that is used twice counts twice. */
    public const int MAX_PARTS = 100;

    public const int MAX_DEPTH = 20;

    /** @var array<string, array{list<FormulaKind>, FormulaKind}> what each takes and what it makes */
    public const array FUNCTIONS = [
        'length' => [[FormulaKind::Text], FormulaKind::Number],
        'lower' => [[FormulaKind::Text], FormulaKind::Text],
        'number' => [[FormulaKind::Text], FormulaKind::Number],
        'replace' => [[FormulaKind::Text, FormulaKind::Text, FormulaKind::Text], FormulaKind::Text],
        'round' => [[FormulaKind::Number, FormulaKind::Number], FormulaKind::Number],
        'substring' => [[FormulaKind::Text, FormulaKind::Number, FormulaKind::Number], FormulaKind::Text],
        'trim' => [[FormulaKind::Text], FormulaKind::Text],
        'upper' => [[FormulaKind::Text], FormulaKind::Text],
    ];

    /** @var array<string, MappingError> each complaint once */
    private array $findings = [];

    /** @var array<string, PlacedField> the fields it names */
    private array $sources = [];

    private int $parts = 0;

    private function __construct(private readonly PlacedFields $former, private readonly ?PlacedField $list) {}

    /** @throws FormulaNotValid with everything that is wrong */
    public static function of(FormulaText $formula, SimpleField $for, PlacedFields $former, ?PlacedField $list): Formula
    {
        $check = new self($former, $list);

        try {
            $operand = $check->operand(ExpressionTree::of($formula->value), 1);
        } catch (ExpressionNotReadable $refusal) {
            $operand = $check->refuse('migration.formula_not_valid', $refusal->getMessage());
        }

        $wanted = FormulaKind::of($for);

        // Dates and moments are read from a text too, as the field reads them.
        if ($operand?->kind !== null && $operand->kind !== $wanted && !($operand->kind === FormulaKind::Text && ($wanted === FormulaKind::Date || $wanted === FormulaKind::DateTime))) {
            $check->refuse('migration.formula_not_valid', \sprintf('It makes %s, and the field takes %s.', $operand->kind->value, $wanted->value));
        }

        return $operand !== null && $check->findings === [] ? new CheckedFormula($operand, ...array_values($check->sources)) : throw new FormulaNotValid(ErrorReport::of(...array_values($check->findings)));
    }

    private function operand(Node $node, int $depth): ?Operand
    {
        if (++$this->parts > self::MAX_PARTS || $depth > self::MAX_DEPTH) {
            return $this->refuse('migration.formula_not_valid', \sprintf('A formula has at most %d parts, and at most %d inside each other.', self::MAX_PARTS, self::MAX_DEPTH));
        }

        return match (true) {
            $node instanceof ConstantNode => $this->constant($node->attributes['value'] ?? null),
            $node instanceof GetAttrNode => $this->field($node),
            $node instanceof UnaryNode => $this->unary($node, $depth),
            $node instanceof BinaryNode => $this->binary($node, $depth),
            $node instanceof ConditionalNode => $this->conditional($node, $depth),
            $node instanceof NullCoalesceNode => $this->coalesce($node, $depth),
            $node instanceof FunctionNode => $this->call($node, $depth),
            default => $this->notAllowed(),
        };
    }

    private function constant(mixed $value): ?Operand
    {
        if (\is_float($value) && !is_finite($value)) {
            return $this->refuse('migration.formula_not_valid', 'A number is too large.');
        }

        return match (true) {
            $value === null => new Operand(null, static fn(): null => null),
            \is_string($value) => new Operand(FormulaKind::Text, static fn(FormerValues $values, FormulaWork $work): string => $work->read($value), constant: $value),
            \is_int($value), \is_float($value) => new Operand(FormulaKind::Number, static fn(): int|float => $value),
            \is_bool($value) => new Operand(FormulaKind::Boolean, static fn(): bool => $value),
            default => $this->notAllowed(),
        };
    }

    private function field(GetAttrNode $node): ?Operand
    {
        $path = self::path($node);

        if ($path === null || !str_starts_with($path, 'old.')) {
            return $this->notAllowed();
        }

        $path = substr($path, 4);

        try {
            $field = $this->former->at(new FieldPath($path));
        } catch (ValueNotValid) {
            $field = null;
        }

        if ($field === null) {
            return $this->refuse('migration.unknown_field', \sprintf('The former definition has no field "%s".', $path));
        }

        if (!$field->field instanceof SimpleField || $field->field instanceof FileField) {
            return $this->refuse('migration.formula_not_valid', \sprintf('"%s" is not a field with one value to compute with.', $path));
        }

        if ($field->isInList() && $field->part?->path->value !== $this->list?->path->value) {
            return $this->refuse('migration.formula_not_valid', \sprintf('"%s" has a value in every entry of its list. Only a field of the same list can be computed from it.', $path));
        }

        $this->sources[$path] = $field;
        $value = static function (FormerValues $values) use ($field): ?SimpleValue {
            $value = $values->of($field);

            return $value instanceof SimpleValue ? $value : null;
        };

        return new Operand(
            FormulaKind::of($field->field),
            static function (FormerValues $values, FormulaWork $work) use ($value): string|int|float|bool|null {
                $found = $value($values)?->toJson();

                return \is_string($found) ? $work->read($found) : $found;
            },
            static function (FormerValues $values, FormulaWork $work) use ($value): ?string {
                $found = $value($values);

                // A decimal keeps the digits of its scale.
                return $found === null ? null : $work->read(FormulaWork::written($found instanceof DecimalValue ? $found->value : $found->toJson()));
            },
        );
    }

    /** @return string|null null when it is something else than names with dots between them */
    private static function path(Node $node): ?string
    {
        if ($node instanceof NameNode) {
            return \is_string($node->attributes['name']) ? $node->attributes['name'] : null;
        }

        if (!$node instanceof GetAttrNode || $node->attributes['type'] !== GetAttrNode::PROPERTY_CALL) {
            return null;
        }

        $attribute = $node->nodes['attribute'];
        $within = $node->nodes['node'] instanceof Node ? self::path($node->nodes['node']) : null;
        $name = $attribute instanceof ConstantNode && !$attribute->isNullSafe ? $attribute->attributes['value'] : null;

        return $within !== null && \is_string($name) ? $within . '.' . $name : null;
    }

    private function unary(UnaryNode $node, int $depth): ?Operand
    {
        [$given] = $this->operands($depth, $node->nodes['node']);

        return match ($node->attributes['operator']) {
            'not', '!' => $this->make(FormulaKind::Boolean, [FormulaKind::Boolean], static fn(FormulaWork $work, Arguments $given): bool => !$given->isTrue(), $given),
            '-' => $this->make(FormulaKind::Number, [FormulaKind::Number], static fn(FormulaWork $work, Arguments $given): int|float => $work->calculate('-', 0, $given->number()), $given),
            default => $this->notAllowed(),
        };
    }

    private function binary(BinaryNode $node, int $depth): ?Operand
    {
        $operator = $node->attributes['operator'];
        [$left, $right] = $this->operands($depth, $node->nodes['left'], $node->nodes['right']);
        $two = static fn(FormulaKind $kind): array => [$kind, $kind];

        return match ($operator) {
            '~' => $this->make(FormulaKind::Text, $two(FormulaKind::Text), static fn(FormulaWork $work, Arguments $given): string => $work->join($given->text(), $given->text(1)), $left?->asText(), $right?->asText()),
            '+', '-', '*', '/' => $this->make(FormulaKind::Number, $two(FormulaKind::Number), static fn(FormulaWork $work, Arguments $given): int|float => $work->calculate($operator, $given->number(), $given->number(1)), $left, $right),
            'and', '&&' => $this->decided(false, $left, $right),
            'or', '||' => $this->decided(true, $left, $right),
            '==', '!=', '<', '<=', '>', '>=' => $left === null || $right === null ? null : $this->comparison($operator, $left, $right),
            default => $this->notAllowed(),
        };
    }

    private function comparison(string $operator, Operand $left, Operand $right): ?Operand
    {
        $isEquality = $operator === '==' || $operator === '!=';

        if ($left->kind === null || $right->kind === null) {
            // Only here a value that is not there is told from one that is.
            return $isEquality
                ? new Operand(FormulaKind::Boolean, static fn(FormerValues $values, FormulaWork $work): bool => ($left->value($values, $work) === $right->value($values, $work)) === ($operator === '=='))
                : $this->refuse('migration.formula_not_valid', 'Only "==" and "!=" compare with null.');
        }

        $left = $this->likeOther($left, $right);
        $right = $left === null ? null : $this->likeOther($right, $left);

        if ($left === null || $right === null) {
            return null;
        }

        if ($left->kind !== $right->kind || (!$isEquality && $left->kind?->isOrdered() !== true)) {
            return $this->refuse('migration.formula_not_valid', \sprintf('"%s" does not compare %s with %s.', $operator, $left->kind->value ?? '', $right->kind->value ?? ''));
        }

        return Operand::madeOf(FormulaKind::Boolean, static fn(FormulaWork $work, Arguments $given): bool => match ($operator) {
            '==' => $given->order() === 0,
            '!=' => $given->order() !== 0,
            '<' => $given->order() < 0,
            '<=' => $given->order() <= 0,
            '>' => $given->order() > 0,
            default => $given->order() >= 0,
        }, $left, $right);
    }

    /** @param bool $deciding the answer that one side gives alone, also when the other one has no value */
    private function decided(bool $deciding, ?Operand $left, ?Operand $right): ?Operand
    {
        foreach ([$left, $right] as $one) {
            if ($one !== null && $one->kind !== FormulaKind::Boolean) {
                $this->misplaced($one, FormulaKind::Boolean);
            }
        }

        return $left?->kind !== FormulaKind::Boolean || $right?->kind !== FormulaKind::Boolean ? null : new Operand(FormulaKind::Boolean, static function (FormerValues $values, FormulaWork $work) use ($deciding, $left, $right): ?bool {
            $one = $left->value($values, $work);
            $other = $one === $deciding ? $one : $right->value($values, $work);

            return match (true) {
                $other === $deciding => $deciding,
                $one === null || $other === null => null,
                default => !$deciding,
            };
        });
    }

    /** A date in a formula is a text, and is read as the one it is compared with. */
    private function likeOther(Operand $one, Operand $other): ?Operand
    {
        if ($one->constant === null || ($other->kind !== FormulaKind::Date && $other->kind !== FormulaKind::DateTime)) {
            return $one;
        }

        try {
            $read = $other->kind === FormulaKind::Date ? new DateValue($one->constant) : new DateTimeValue($one->constant);
        } catch (ValueNotValid $refusal) {
            return $this->refuse('migration.formula_not_valid', $refusal->getMessage());
        }

        return new Operand($other->kind, static fn(): string|int|bool => $read->value);
    }

    private function conditional(ConditionalNode $node, int $depth): ?Operand
    {
        if ($node->nodes['expr1'] === $node->nodes['expr2']) {
            return $this->refuse('migration.formula_not_valid', 'There is no "?:". Use "??" for a value that is not there.');
        }

        [$condition, $then, $else] = $this->operands($depth, $node->nodes['expr1'], $node->nodes['expr2'], $node->nodes['expr3']);

        if ($condition === null || $then === null || $else === null) {
            return null;
        }

        if ($condition->kind !== FormulaKind::Boolean) {
            return $this->refuse('migration.formula_not_valid', 'Before "?" comes something that is true or false.');
        }

        return $this->either($then, $else, static fn(FormerValues $values, FormulaWork $work): string|int|float|bool|null => match ($condition->value($values, $work)) {
            true => $then->value($values, $work),
            false => $else->value($values, $work),
            default => null,
        });
    }

    private function coalesce(NullCoalesceNode $node, int $depth): ?Operand
    {
        [$first, $second] = $this->operands($depth, $node->nodes['expr1'], $node->nodes['expr2']);

        return $first === null || $second === null
            ? null
            : $this->either($first, $second, static fn(FormerValues $values, FormulaWork $work): string|int|float|bool|null => $first->value($values, $work) ?? $second->value($values, $work));
    }

    /** @param \Closure(FormerValues, FormulaWork): (string|int|float|bool|null) $value */
    private function either(Operand $one, Operand $other, \Closure $value): ?Operand
    {
        return $one->kind !== null && $other->kind !== null && $one->kind !== $other->kind
            ? $this->refuse('migration.formula_not_valid', \sprintf('It would be %s or %s. Both have to be of one kind.', $one->kind->value, $other->kind->value))
            : new Operand($one->kind ?? $other->kind, $value);
    }

    private function call(FunctionNode $node, int $depth): ?Operand
    {
        $name = $node->attributes['name'];
        $arguments = $this->operands($depth, ...($node->nodes['arguments'] instanceof Node ? $node->nodes['arguments']->nodes : []));

        if (!\is_string($name) || !isset(self::FUNCTIONS[$name])) {
            return $this->refuse('migration.formula_not_valid', \sprintf('The functions are: %s.', implode(', ', array_keys(self::FUNCTIONS))));
        }

        [$takes, $makes] = self::FUNCTIONS[$name];

        if (\count($arguments) !== \count($takes)) {
            return $this->refuse('migration.formula_not_valid', \sprintf('"%s" takes %d value(s).', $name, \count($takes)));
        }

        return $this->make($makes, $takes, static fn(FormulaWork $work, Arguments $given): string|int|float => match ($name) {
            'length' => $work->length($given->text()),
            'lower' => $work->lower($given->text()),
            'number' => $work->number($given->text()),
            'replace' => $work->replace($given->text(), $given->text(1), $given->text(2)),
            'round' => $work->round($given->number(), $given->number(1)),
            'substring' => $work->substring($given->text(), $given->number(1), $given->number(2)),
            'trim' => $work->trim($given->text()),
            default => $work->upper($given->text()),
        }, ...$arguments);
    }

    /**
     * @param list<FormulaKind> $takes
     * @param \Closure(FormulaWork, Arguments): (string|int|float|bool) $make
     */
    private function make(FormulaKind $kind, array $takes, \Closure $make, ?Operand ...$given): ?Operand
    {
        $operands = [];

        foreach (array_values($given) as $index => $one) {
            if ($one !== null && $one->kind !== $takes[$index]) {
                $this->misplaced($one, $takes[$index]);
            } elseif ($one !== null) {
                $operands[] = $one;
            }
        }

        return \count($operands) === \count($takes) ? Operand::madeOf($kind, $make, ...$operands) : null;
    }

    /** @return list<Operand|null> */
    private function operands(int $depth, mixed ...$nodes): array
    {
        return array_map(fn(mixed $node): ?Operand => $node instanceof Node ? $this->operand($node, $depth + 1) : $this->notAllowed(), array_values($nodes));
    }

    private function misplaced(Operand $one, FormulaKind $wanted): void
    {
        $this->refuse('migration.formula_not_valid', \sprintf('There is %s where %s belongs.', $one->kind->value ?? 'null', $wanted->value));
    }

    private function notAllowed(): null
    {
        return $this->refuse('migration.formula_not_valid', 'A formula is made of fields such as old.title, values, the operators ~ + - * / == != < <= > >= and or not ?? and "? :", and the functions.');
    }

    private function refuse(string $code, string $message): null
    {
        $this->findings[$message] = new MappingError(JsonPointer::root(), $code, $message);

        return null;
    }
}
