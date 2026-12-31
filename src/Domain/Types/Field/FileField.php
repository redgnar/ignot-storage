<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Files\Exception\FileNotAccepted;
use App\Domain\Files\Exception\FileTooLarge;
use App\Domain\Files\FileFacts;
use App\Domain\Types\Description;
use App\Domain\Types\Value\FileValue;
use Ingot\Attribute\Name as Key;
use Ingot\Tree\JsonNode;

/** Holds the id of a file that was uploaded for it. */
final class FileField extends SimpleField
{
    public function __construct(
        FieldName $name,
        Classification $classification,
        Description $description,
        bool $required = false,
        bool $filterable = false,
        #[Key('media_types')]
        public readonly MediaTypes $mediaTypes = new MediaTypes(),
        #[Key('max_size')]
        public readonly FileMaxSize $maxSize = new FileMaxSize(),
    ) {
        parent::__construct($name, $classification, $description, $required, $filterable);
    }

    public function read(JsonNode $json): FileValue
    {
        return FileValue::read($json->string());
    }

    /**
     * @param MediaType $found what the content looks like
     *
     * @throws FileTooLarge
     * @throws FileNotAccepted
     */
    public function check(FileFacts $file, MediaType $found): void
    {
        if ($file->size->value > $this->maxSize->value) {
            throw FileTooLarge::over($this->maxSize);
        }

        if (!$this->mediaTypes->allow($file->mediaType)) {
            throw FileNotAccepted::ofType($file->mediaType, $this->mediaTypes);
        }

        if ($file->mediaType->isContradictedBy($found)) {
            throw FileNotAccepted::lookingLike($found, $file->mediaType);
        }
    }
}
