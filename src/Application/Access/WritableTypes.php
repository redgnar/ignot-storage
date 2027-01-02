<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Access\WriteAction;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;

/** The one place that decides what somebody with a token may write. Whatever cannot be decided is refused. */
final readonly class WritableTypes
{
    public function __construct(private VisibleTypes $types, private GetType $getType) {}

    /**
     * @throws TypeNotFound also for a type the profile does not name
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function find(Reader $reader, TypeName $name): WritableType
    {
        $visible = $this->types->find($reader, $name);
        $rule = $reader->ruleOf($name) ?? throw TypeNotFound::named($name->value);
        $type = ($this->getType)($name);
        $conditions = [];

        foreach ($reader->writesAs === null ? [] : WriteAction::cases() as $action) {
            $permission = $rule->may->of($action);

            if ($permission === null || !WriteFit::findings($rule, $type->definition->fields, $type->beginnings, $action)->isEmpty()) {
                continue;
            }

            try {
                $conditions[$action->value] = $permission->filter === null ? null : FilterParser::filled($permission->filter->expression, $type->definition->fields, $reader->values);
            } catch (QueryNotValid|ValueNotValid) {
                // A condition nobody can ask for is met by nothing.
                continue;
            }
        }

        return new WritableType($visible, $rule, $type, $conditions);
    }
}
