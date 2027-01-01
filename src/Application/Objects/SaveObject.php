<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ChangedObject;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\DataObject;
use App\Domain\Types\Type;
use Ingot\Error\ErrorReport;

final readonly class SaveObject
{
    public function __construct(private SaveObjects $saveObjects) {}

    /** @return ErrorReport what its content names and cannot have; then nothing was written */
    public function __invoke(Type $type, DataObject $object): ErrorReport
    {
        $written = new ChangedObjects(ChangedObject::of($type, $object));
        $checked = $this->saveObjects->check($written);

        if ($checked->findings->areNone()) {
            $this->saveObjects->save($checked, $written);
        }

        return $checked->findings->of($type->definition->name, $object->id);
    }
}
