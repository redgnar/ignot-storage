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
     * As find(), for a type that is read already.
     *
     * @return VisibleType|null null when it does not exist for who reads
     *
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function see(Reader $reader, Type $type): ?VisibleType
    {
        $rule = $reader->ruleOf($type->definition->name);

        return $rule === null ? null : $this->visible($reader, $rule, $type, $reader->types());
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
    public function withChanges(Reader $reader, TypeName $name): Type
    {
        $visible = $this->find($reader, $name);

        return $visible->rows === null ? $visible->type : throw ChangesNotReadable::of($name);
    }

    /**
     * @throws TypeNotReadable
     * @throws AccessTokenRefused
     */
    private function visible(Reader $reader, TypeRule $rule, Type $type, TypeNames $known): VisibleType
    {
        $fields = $type->definition->fields;

        if (!$rule->showsAll($fields)) {
            throw TypeNotReadable::named($rule->type);
        }

        try {
            return new VisibleType($type, $rule->filter === null ? null : FilterParser::filled($rule->filter->expression, $fields, $reader->values), $known);
        } catch (QueryNotValid) {
            throw TypeNotReadable::named($rule->type);
        } catch (ValueNotValid) {
            // Another token can have a value that fits.
            throw new AccessTokenRefused();
        }
    }
}
