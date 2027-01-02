<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Exception\WriteNotAllowed;
use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Access\WritableType;
use App\Application\Access\WritableTypes;
use App\Application\Objects\Exception\ContentInUse;
use App\Application\Objects\Exception\ObjectIdTaken;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Access\WriteAction;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\TypeName;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
use Psr\Clock\ClockInterface;

/** WriteObject for somebody with a token: what they do not see stays as it is, and is not told. */
final readonly class WriteSeenObject
{
    public function __construct(
        private WritableTypes $types,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private ObjectRegistry $registry,
        private SaveObject $saveObject,
        private CheckForReader $check,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws WriteNotAllowed
     * @throws TypeIsMigrating
     * @throws ObjectNotFound
     * @throws ObjectIdTaken
     * @throws ObjectIsDeleted
     * @throws ObjectNotValid
     * @throws UnexpectedRevision
     * @throws ContentInUse
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, ObjectDocument $document, Reader $reader, ?ExpectedRevision $expected = null): WriteOutcome
    {
        $seen = null;

        try {
            return $this->transaction->run(function () use ($reader, $typeName, $id, $document, $expected, &$seen): WriteOutcome {
                $type = $this->types->find($reader, $typeName);
                $seen = $type->visible;
                $author = $reader->writesAs;

                if ($author === null || (!$type->may(WriteAction::Create) && !$type->may(WriteAction::Change))) {
                    throw WriteNotAllowed::inType($typeName, $reader->profile);
                }

                $type->type->refuseWhileMigrating();
                $object = $this->objects->find($type->type, $id);

                if ($object !== null && $object->content === null && $type->visible->rows === null) {
                    throw ObjectIsDeleted::of($id);
                }

                return $object?->content !== null && $this->reaches($type->visible, $id)
                    ? $this->change($reader, $type, $object, $object->content, $document, $author, $expected)
                    : $this->create($reader, $type, $id, $object !== null, $document, $author, $expected);
            }, $typeName);
        } catch (ValueTaken $refusal) {
            throw $seen instanceof VisibleType ? ContentInUse::by($refusal, $seen) : $refusal;
        }
    }

    private function create(Reader $reader, WritableType $type, ObjectId $id, bool $isTaken, ObjectDocument $document, CallerIdentity $author, ?ExpectedRevision $expected): WriteOutcome
    {
        if (!$type->may(WriteAction::Create)) {
            throw ObjectNotFound::of($type->type->definition->name, $id);
        }

        if ($isTaken) {
            throw ObjectIdTaken::of($id);
        }

        $expected?->check(null);
        $content = $type->contentOf($document, null);
        $object = DataObject::create($id, $content, new Authorship($author, $this->clock->now()));
        $this->save($reader, $type, $object, $content, null, WriteAction::Create);

        return new WriteOutcome(true, $object->revision);
    }

    private function change(Reader $reader, WritableType $type, DataObject $object, ObjectContent $before, ObjectDocument $document, CallerIdentity $author, ?ExpectedRevision $expected): WriteOutcome
    {
        $isAllowed = $type->may(WriteAction::Change) && $this->reaches($type->reachedBy(WriteAction::Change), $object->id);

        try {
            $content = $type->contentOf($document, $before);
        } catch (ObjectNotValid $refusal) {
            if ($isAllowed) {
                // Otherwise a field somebody else has changed would look like one that may not be changed.
                $expected?->check($object->revision);

                throw $refusal;
            }

            $content = null;
        }

        if ($content?->equals($before) === true) {
            return new WriteOutcome(false, $object->revision);
        }

        if ($content === null || !$isAllowed) {
            throw WriteNotAllowed::inType($type->type->definition->name, $reader->profile);
        }

        $object->change($content, new Authorship($author, $this->clock->now()), $expected);
        $this->save($reader, $type, $object, $content, $before, WriteAction::Change);

        return new WriteOutcome(false, $object->revision);
    }

    /** @throws ObjectNotValid */
    private function save(Reader $reader, WritableType $type, DataObject $object, ObjectContent $content, ?ObjectContent $before, WriteAction $action): void
    {
        $fields = $type->type->definition->fields;
        $itself = new ObjectKeys(new ObjectKey($type->type->definition->name, $object->id));
        $findings = ($this->saveObject)($type->type, $object, fn(ErrorReport $found): ErrorReport => ($this->check)($reader, $type->visible, $fields, $content, $before, $found, $itself));

        if ($findings->isEmpty() && !$this->reaches($type->reachedBy($action), $object->id)) {
            $findings = ErrorReport::of(new MappingError(JsonPointer::root(), 'object.out_of_reach', 'With this content the object would be out of reach for this access token.'));
        }

        if (!$findings->isEmpty()) {
            throw new ObjectNotValid($findings);
        }
    }

    private function reaches(VisibleType $type, ObjectId $id): bool
    {
        return \count($this->registry->visible($type, new ObjectIds($id))) === 1;
    }
}
