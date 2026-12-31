<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Application\Files\Port\ContentInspector;
use App\Application\Files\Port\FileStorage;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\LocatedField;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Objects\QueryFinding;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Files\Exception\FileIdTaken;
use App\Domain\Files\Exception\FileIsRemoved;
use App\Domain\Files\Exception\FileNotAccepted;
use App\Domain\Files\Exception\FileTooLarge;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileId;
use App\Domain\Files\FileRepository;
use App\Domain\Files\StoredFile;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class UploadFile
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private FileRepository $files,
        private FileStorage $storage,
        private ContentInspector $inspector,
        private ClockInterface $clock,
    ) {}

    /**
     * An upload that broke off is finished by repeating it.
     *
     * @param string $path of the field, as it was asked for
     *
     * @return bool false when the file was there already
     *
     * @throws TypeNotFound
     * @throws QueryNotValid
     * @throws FileTooLarge
     * @throws FileNotAccepted
     * @throws FileIdTaken
     * @throws FileIsRemoved when it had been uploaded before, and was removed since
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, FileId $id, string $path, FileUpload $upload, CallerIdentity $caller): bool
    {
        $type = ($this->getType)($typeName);
        $located = LocatedField::find($type->definition->fields, $path);

        if (!$located instanceof LocatedField || !$located->field instanceof FileField) {
            throw new QueryNotValid(new QueryFinding('field', 'query.no_file_field', \sprintf('The type "%s" has no file field "%s".', $typeName->value, $path)));
        }

        $field = new FieldPath($located->path());
        $content = $this->inspector->inspect($upload->content);
        $facts = new FileFacts($upload->name, $upload->mediaType, $content->size, $content->hash);
        $located->field->check($facts, $content->looksLike);

        // Committed before the first byte is stored, so that no byte is there without a row that knows of it.
        $file = $this->transaction->run(function () use ($type, $id, $field, $facts, $caller): StoredFile {
            $file = $this->files->find($type, $id);
            $authorship = new Authorship($caller, $this->clock->now());

            if ($file === null) {
                $file = StoredFile::upload($id, $field, $facts, $authorship);
                $this->files->add($type, $file);
            } else {
                $file->uploadAgain($field, $facts, $authorship);
                $this->files->save($type, $file);
            }

            return $file;
        });

        if ($file->isStored()) {
            return false;
        }

        $this->storage->put($typeName, $id, $upload->content);
        $this->transaction->run(function () use ($type, $id): void {
            // Sent twice at once, it can be complete already and belong to an object, or be gone with it.
            $file = $this->files->find($type, $id);

            if ($file === null) {
                $this->storage->remove($type->definition->name, $id);

                throw FileIsRemoved::of($id);
            }

            $file->complete();
            $this->files->save($type, $file);
        });

        return true;
    }
}
