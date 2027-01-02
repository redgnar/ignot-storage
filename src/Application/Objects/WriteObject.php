<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class WriteObject
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private SaveObject $saveObject,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it with the same content changes nothing.
     *
     * @param bool $restore whether it may bring a deleted object of a versioned type back
     *
     * @throws TypeNotFound
     * @throws TypeIsMigrating
     * @throws ObjectNotValid
     * @throws ObjectIsDeleted
     * @throws UnexpectedRevision
     * @throws ValueTaken
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, ObjectDocument $document, CallerIdentity $caller, ?ExpectedRevision $expected = null, bool $restore = false): WriteOutcome
    {
        return $this->transaction->run(function () use ($typeName, $id, $document, $caller, $expected, $restore): WriteOutcome {
            $type = ($this->getType)($typeName);
            $type->refuseWhileMigrating();
            $content = ObjectContentParser::parse($type->definition->fields, $document->json);
            $object = $this->objects->find($type, $id);
            $authorship = new Authorship($caller, $this->clock->now());

            if ($object === null) {
                $expected?->check(null);
                $object = DataObject::create($id, $content, $authorship);
                $this->save($type, $object);

                return new WriteOutcome(true, $object->revision);
            }

            $before = $object->revision;
            $object->change($content, $authorship, $expected, $restore && $type->definition->versioned);

            if ($object->revision !== $before) {
                $this->save($type, $object);
            }

            return new WriteOutcome(false, $object->revision);
        }, $typeName);
    }

    /** @throws ObjectNotValid */
    private function save(Type $type, DataObject $object): void
    {
        $findings = ($this->saveObject)($type, $object);

        if (!$findings->isEmpty()) {
            throw new ObjectNotValid($findings);
        }
    }
}
