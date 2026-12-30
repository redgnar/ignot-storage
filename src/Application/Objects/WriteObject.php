<?php

declare(strict_types=1);

namespace App\Application\Objects;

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
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class WriteObject
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private CheckReferences $checkReferences,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it with the same content changes nothing.
     *
     * @throws TypeNotFound
     * @throws ObjectNotValid
     * @throws ObjectIsDeleted
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, ObjectDocument $document, CallerIdentity $caller, ?ExpectedRevision $expected = null): WriteOutcome
    {
        $type = ($this->getType)($typeName);
        $content = ObjectContentParser::parse($type->definition->fields, $document->json);

        return $this->transaction->run(function () use ($type, $id, $content, $caller, $expected): WriteOutcome {
            $object = $this->objects->find($type, $id);
            $authorship = new Authorship($caller, $this->clock->now());

            if ($object === null) {
                $expected?->check(null);
                $object = DataObject::create($id, $content, $authorship);
                $this->save($type, $object, $content);

                return new WriteOutcome(true, $object->revision);
            }

            $before = $object->revision;
            $object->change($content, $authorship, $expected);

            if ($object->revision !== $before) {
                $this->save($type, $object, $content);
            }

            return new WriteOutcome(false, $object->revision);
        });
    }

    /** @throws ObjectNotValid */
    private function save(Type $type, DataObject $object, ObjectContent $content): void
    {
        $findings = ($this->checkReferences)($type, $object->id, $content);

        if (!$findings->isEmpty()) {
            throw new ObjectNotValid($findings);
        }

        $this->objects->save($type, $object);
    }
}
