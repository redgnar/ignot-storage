<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\ChangesNotReadable;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\LocatedField;
use App\Application\Objects\PointingField;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Application\Types\TypeNames;
use App\Domain\Access\TypeRule;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

/** The one place that decides what somebody may reach. Whatever cannot be decided is closed. */
final readonly class VisibleTypes
{
    public function __construct(private GetType $getType) {}

    /**
     * @throws TypeNotFound also for a type the profile does not name
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function find(Reader $reader, TypeName $name): VisibleType
    {
        return $this->visible($reader, $reader->ruleOf($name) ?? throw TypeNotFound::named($name->value), ($this->getType)($name), $reader->types());
    }

    /**
     * The type of a field that points at others.
     *
     * @return VisibleType|null null when the type, or the field in it, does not exist for who reads, or the rule does not fit the type
     *
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function through(Reader $reader, PointingField $field): ?VisibleType
    {
        $rule = $reader->ruleOf($field->type->definition->name);
        $shown = $rule?->shown($field->type->definition->fields);

        // Before the type is judged: a refusal would say that something points there.
        if ($rule === null || $shown === null || !LocatedField::find($shown, $field->field->path()) instanceof LocatedField) {
            return null;
        }

        try {
            return $this->visible($reader, $rule, $field->type, $reader->types());
        } catch (TypeNotReadable) {
            // The rule may hide this field under the name it had.
            return null;
        }
    }

    /**
     * As find(), and also with a token for one file: whether it is that one is not checked here.
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws AccessTokenRefused
     */
    public function withFiles(Reader $reader, TypeName $name): VisibleType
    {
        return $this->visible($reader, $reader->ruleOfFiles($name) ?? throw TypeNotFound::named($name->value), ($this->getType)($name), new TypeNames());
    }

    /**
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws TypeNotVersioned
     */
    public function versioned(Reader $reader, TypeName $name): VisibleType
    {
        $visible = $this->find($reader, $name);

        return $visible->type->definition->versioned ? $visible : throw TypeNotVersioned::named($name);
    }

    /**
     * Changes name every object of a type, the deleted ones too.
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws ChangesNotReadable
     */
    public function withChanges(Reader $reader, TypeName $name): VisibleType
    {
        $visible = $this->find($reader, $name);

        return $visible->rows === null ? $visible : throw ChangesNotReadable::of($name, $reader->profile);
    }

    /**
     * As withChanges(), for whoever asks which types they are.
     *
     * @return VisibleType|null null when its changes cannot be read
     *
     * @throws TypeNotFound
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function followed(Reader $reader, TypeName $name): ?VisibleType
    {
        $rule = $reader->ruleOf($name);

        // A value that does not fit the filter would refuse every type.
        if ($rule === null || $rule->filter !== null) {
            return null;
        }

        try {
            return $this->find($reader, $name);
        } catch (TypeNotReadable) {
            return null;
        }
    }

    /**
     * @throws TypeNotReadable
     * @throws AccessTokenRefused
     */
    private function visible(Reader $reader, TypeRule $rule, Type $type, ?TypeNames $known): VisibleType
    {
        if (!RuleFit::findings($rule, $type->definition->fields, $type->beginnings)->isEmpty()) {
            throw TypeNotReadable::named($rule->type, $reader->profile);
        }

        try {
            // The filter of a profile can use what is hidden or masked for its readers.
            $rows = $rule->filter === null ? null : FilterParser::filled($rule->filter->expression, $type->definition->fields, $reader->values);

            return VisibleType::by($rule, $type, $rows, $known) ?? throw TypeNotReadable::named($rule->type, $reader->profile);
        } catch (QueryNotValid) {
            throw TypeNotReadable::named($rule->type, $reader->profile);
        } catch (ValueNotValid) {
            // Another token can have a value that fits.
            throw new AccessTokenRefused(RefusalReason::ValueUnfit, $reader->profile);
        }
    }
}
