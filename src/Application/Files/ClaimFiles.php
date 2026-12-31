<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Domain\Files\Exception\FileNotAvailable;
use App\Domain\Files\FileIds;
use App\Domain\Files\FileRepository;
use App\Domain\Files\ObjectFiles;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;

final readonly class ClaimFiles
{
    public function __construct(private FileRepository $files) {}

    /** Belongs in the transaction of the write: nobody else can take the files until its end. */
    public function __invoke(Type $type, ObjectId $id, ObjectContent $content): FileClaim
    {
        $named = ObjectFiles::in($type->definition->fields, $content);
        $ids = $named->ids();
        $files = \count($ids) === 0 ? new StoredFiles() : $this->files->findAll($type, $ids);
        $new = $findings = [];

        foreach ($named as $one) {
            try {
                $file = $files->of($one->id) ?? throw FileNotAvailable::notThere($one->id);

                if ($file->giveTo($id, $one->field)) {
                    $new[] = $one->id;
                }
            } catch (FileNotAvailable $refusal) {
                $findings[] = new MappingError($one->at, $refusal->finding, $refusal->getMessage(), $one->id->value);
            }
        }

        return new FileClaim($ids, new FileIds(...$new), ErrorReport::of(...$findings));
    }
}
