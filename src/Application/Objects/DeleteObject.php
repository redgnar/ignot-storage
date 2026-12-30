<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\Exception\TypeNotErasable;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\ReferrerReader;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class DeleteObject
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private ReferrerReader $referrers,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it changes nothing.
     *
     * @param bool $erase whether the content of the revisions goes too
     *
     * @return RevisionNumber the one the object is at afterwards
     *
     * @throws TypeNotFound
     * @throws TypeNotErasable
     * @throws ObjectNotFound
     * @throws ObjectReferenced
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, bool $erase, CallerIdentity $caller, ?ExpectedRevision $expected = null): RevisionNumber
    {
        $type = ($this->getType)($typeName);

        if ($erase && !$type->definition->erasable) {
            throw TypeNotErasable::named($typeName);
        }

        return $this->transaction->run(function () use ($type, $typeName, $id, $erase, $caller, $expected): RevisionNumber {
            $object = $this->objects->findToDelete($type, $id) ?? throw ObjectNotFound::of($typeName, $id);
            $authorship = new Authorship($caller, $this->clock->now());
            $erase ? $object->erase($authorship, $expected) : $object->delete($authorship, $expected);
            // Read under the lock: nothing can start to point at the object any more.
            $referrers = $this->referrers->of($typeName, $id);

            if (!$referrers->areNone()) {
                throw ObjectReferenced::by($referrers, $id);
            }

            $this->objects->save($type, $object);

            return $object->revision;
        });
    }
}
