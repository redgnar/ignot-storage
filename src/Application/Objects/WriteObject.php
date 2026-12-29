<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class WriteObject
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it with the same content changes nothing.
     *
     * @return bool whether the object is new
     *
     * @throws TypeNotFound
     * @throws TypeNotVersioned
     * @throws ObjectNotValid
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, ObjectDocument $document, CallerIdentity $caller, KeepRevision $keepRevision): bool
    {
        $type = ($this->getType)($typeName);

        if ($keepRevision === KeepRevision::Yes && !$type->definition->versioned) {
            throw TypeNotVersioned::named($typeName);
        }

        $keep = $type->definition->versioned && $keepRevision !== KeepRevision::No;
        $content = ObjectContentParser::parse($type->definition->fields, $document->json);

        return $this->transaction->run(function () use ($type, $id, $content, $caller, $keep): bool {
            $object = $this->objects->find($type, $id);
            $authorship = new Authorship($caller, $this->clock->now());

            if ($object === null) {
                $this->objects->save($type, DataObject::create($id, $content, $authorship, $keep));

                return true;
            }

            $object->change($content, $authorship, $keep);
            $this->objects->save($type, $object);

            return false;
        });
    }
}
