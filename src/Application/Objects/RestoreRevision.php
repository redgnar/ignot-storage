<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\RevisionReader;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\RevisionWithoutContent;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class RestoreRevision
{
    public function __construct(
        private GetVersionedType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private RevisionReader $revisions,
        private SaveObject $saveObject,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it changes nothing.
     *
     * @return RevisionNumber the one the object is at afterwards
     *
     * @throws TypeNotFound
     * @throws TypeNotVersioned
     * @throws ObjectNotFound
     * @throws RevisionNotFound
     * @throws RevisionNotRestorable
     * @throws RevisionWithoutContent
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, RevisionNumber $number, CallerIdentity $caller, ?ExpectedRevision $expected): RevisionNumber
    {
        $type = ($this->getType)($typeName);

        return $this->transaction->run(function () use ($type, $id, $number, $caller, $expected): RevisionNumber {
            $object = $this->objects->find($type, $id) ?? throw ObjectNotFound::of($type->definition->name, $id);
            $revision = $this->revisions->find(VisibleType::everything($type), $id, $number) ?? throw RevisionNotFound::of($id, $number);
            $before = $object->revision;
            $object->restore($revision, new Authorship($caller, $this->clock->now()), $expected);

            if ($object->revision === $before) {
                return $before;
            }

            $findings = ($this->saveObject)($type, $object);

            if (!$findings->isEmpty()) {
                throw RevisionNotRestorable::for($number, $findings);
            }

            return $object->revision;
        });
    }
}
