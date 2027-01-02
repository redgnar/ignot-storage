<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Port\ValueHolders;
use App\Domain\Objects\ChangedObject;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectKey;
use App\Domain\Types\Type;
use Ingot\Error\ErrorReport;

final readonly class SaveObject
{
    public function __construct(private SaveObjects $saveObjects, private ValueHolders $holders) {}

    /**
     * @return ErrorReport what its content names and cannot have; then nothing was written
     *
     * @throws ValueTaken
     */
    public function __invoke(Type $type, DataObject $object): ErrorReport
    {
        $written = new ChangedObjects(ChangedObject::of($type, $object));
        $checked = $this->saveObjects->check($written);

        if ($checked->findings->areNone()) {
            $taken = TakenValues::find($this->holders, $type, $object->id, $object->content ?? throw new \LogicException('A deletion is not saved here.'), UniqueChecks::of($type->definition));

            if (\count($taken) > 0) {
                throw ValueTaken::by($taken, new ObjectKey($type->definition->name, $object->id));
            }

            $this->saveObjects->save($checked, $written);
        }

        return $checked->findings->of($type->definition->name, $object->id);
    }
}
