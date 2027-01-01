<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Files\ClaimFiles;
use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Port\ValueHolders;
use App\Domain\Files\FileRepository;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Type;
use Ingot\Error\ErrorReport;

final readonly class SaveObject
{
    public function __construct(private ObjectRepository $objects, private CheckReferences $checkReferences, private ClaimFiles $claimFiles, private FileRepository $files, private ValueHolders $holders) {}

    /**
     * @return ErrorReport what its content names and cannot have; then nothing was written
     *
     * @throws ValueTaken
     */
    public function __invoke(Type $type, DataObject $object): ErrorReport
    {
        if ($object->content === null) {
            throw new \LogicException('A deletion is not saved here.');
        }

        $references = ($this->checkReferences)($type, $object->id, $object->content);
        $claim = ($this->claimFiles)($type, $object->id, $object->content);
        $findings = ErrorReport::of(...\array_slice([...$references->errors, ...$claim->findings->errors], 0, ObjectContentParser::MAX_FINDINGS));

        if ($findings->isEmpty()) {
            $taken = $this->holders->of($type, $object->id, $object->content);

            if (\count($taken) > 0) {
                throw ValueTaken::by($taken, $object->id);
            }

            // Without revisions nothing can bring back a file that is not named any more.
            if (!$type->definition->versioned && $type->definition->fields->haveFiles()) {
                $this->files->remove($type, $this->files->named($type, $object->id)->without($claim->named), $object->changed->at);
            }

            $this->objects->save($type, $object);

            // Only now is there an object they can belong to.
            $this->files->give($type, $claim->new, $object->id);
        }

        return $findings;
    }
}
