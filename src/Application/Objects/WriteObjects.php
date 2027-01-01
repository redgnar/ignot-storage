<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\DeletionTooLarge;
use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Exception\WritesRefused;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ChangedObject;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\ObjectWrite;
use App\Domain\Objects\ObjectWrites;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Type;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
use Psr\Clock\ClockInterface;

/** Puts and deletes several objects, all of them or none. */
final readonly class WriteObjects
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private DeleteTogether $deleteTogether,
        private SaveObjects $saveObjects,
        private CheckValues $checkValues,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it changes nothing.
     *
     * @throws WritesRefused
     * @throws DeletionTooLarge
     * @throws TypeIsMigrating when an object of a type that is not named would be changed too
     * @throws WriteInterrupted
     */
    public function __invoke(ObjectWrites $writes, CallerIdentity $caller): WrittenObjects
    {
        try {
            return $this->transaction->run(fn(): WrittenObjects => $this->write($writes, $caller), ...$writes->types());
        } catch (ValueTaken $refusal) {
            throw self::refusedBySave($writes, $refusal);
        }
    }

    private function write(ObjectWrites $writes, CallerIdentity $caller): WrittenObjects
    {
        $findings = new WriteFindings();
        $types = $this->types($writes, $findings);
        $contents = $this->contents($writes, $types, $findings);
        $written = $deleted = $targets = [];

        foreach ($writes as $index => $write) {
            $type = $types[$write->type->value] ?? null;
            $key = new ObjectKey($write->type, $write->id);

            if (isset($contents[$index], $type)) {
                $written[] = $key;
                $targets[] = ObjectReferences::in($type->definition->fields, $contents[$index])->targets();
            } elseif ($write->content === null && $type !== null) {
                $deleted[] = $key;
            }
        }

        $deletion = $this->deleteTogether->begin(null, new ObjectKeys(...$written));
        $locked = $this->deleteTogether->lock($deletion, new ObjectKeys(...$deleted), false, new ObjectKeys()->with(...$targets));
        $authorship = new Authorship($caller, $this->clock->now());
        $objects = [];

        foreach ($writes as $index => $write) {
            $type = $types[$write->type->value] ?? null;

            if ($type !== null && ($write->content === null || isset($contents[$index]))) {
                $object = $this->apply($write, $type, $contents[$index] ?? null, $deletion, $authorship, self::at($index, $write), $findings);
                $objects[$index] = $object === null ? null : ChangedObject::of($type, $object);
            }
        }

        self::refuse($findings);
        $objects = array_filter($objects);
        $this->deleteTogether->takeAlong($deletion, $locked, false, $authorship);
        $this->addKept($writes, $deletion, $findings);
        $put = new ChangedObjects(...array_intersect_key($objects, $contents));
        $checked = $this->saveObjects->check($put, $deletion->keys());

        foreach ($writes as $index => $write) {
            $findings->addReport(self::at($index, $write)->append('content'), $checked->findings->of($write->type, $write->id));
        }

        self::refuse($findings);
        $inOrder = $this->inOrder($writes, $objects, $deletion, $authorship);
        $conflicts = ($this->checkValues)($inOrder, $put, $deletion->keys());

        foreach ($writes as $index => $write) {
            foreach ($conflicts->of($write->type, $write->id) as $conflict) {
                $findings->add(self::taken($index, $write, $conflict->finding(), $conflict->value, $conflict->isOfTheStore()));
            }
        }

        self::refuse($findings);
        $this->deleteTogether->removeFiles($deletion, false, $authorship);
        $this->saveObjects->save($checked, $inOrder);
        $this->deleteTogether->remember($deletion);

        return new WrittenObjects(...array_map(
            static fn(ChangedObject $one): WrittenObject => new WrittenObject(new ObjectKey($one->type->definition->name, $one->id), ($one->object() ?? throw new \LogicException('It was just written.'))->revision),
            $objects,
        ));
    }

    /** @return array<string, Type> those that are there and can be written, by their names */
    private function types(ObjectWrites $writes, WriteFindings $findings): array
    {
        $types = $refusals = [];

        foreach ($writes->types() as $name) {
            try {
                $type = ($this->getType)($name);
                $type->refuseWhileMigrating();
                $types[$name->value] = $type;
            } catch (TypeNotFound|TypeIsMigrating $refusal) {
                $refusals[$name->value] = $refusal;
            }
        }

        foreach ($writes as $index => $write) {
            $refusal = $refusals[$write->type->value] ?? null;

            if ($refusal !== null) {
                $isMigrating = $refusal instanceof TypeIsMigrating;
                $findings->add(new WriteFinding(self::at($index, $write)->append('type'), $isMigrating ? 'object.type_is_migrating' : 'object.no_such_type', $refusal->getMessage(), $isMigrating));
            }
        }

        return $types;
    }

    /**
     * @param array<string, Type> $types
     *
     * @return array<int, ObjectContent> by the place of the write
     */
    private function contents(ObjectWrites $writes, array $types, WriteFindings $findings): array
    {
        $contents = [];

        foreach ($writes as $index => $write) {
            if ($write->content === null || !isset($types[$write->type->value])) {
                continue;
            }

            try {
                $contents[$index] = ObjectContentParser::read($types[$write->type->value]->definition->fields, $write->content);
            } catch (ObjectNotValid $refusal) {
                $findings->addReport(self::at($index, $write)->append('content'), $refusal->findings);

                if ($findings->isFull()) {
                    throw new WritesRefused($findings);
                }
            }
        }

        return $contents;
    }

    /** @return DataObject|null as it is afterwards, null when the write is refused */
    private function apply(ObjectWrite $write, Type $type, ?ObjectContent $content, Deletion $deletion, Authorship $authorship, JsonPointer $at, WriteFindings $findings): ?DataObject
    {
        $object = $this->objects->find($type, $write->id);

        if ($object?->content !== null) {
            $deletion->weigh($object->content);
        }

        try {
            if ($content === null) {
                return $this->delete($object, $write, $type, $deletion, $authorship, $at, $findings);
            }

            if ($object === null) {
                $write->expected?->check(null);

                return DataObject::create($write->id, $content, $authorship);
            }

            $object->change($content, $authorship, $write->expected);

            return $object;
        } catch (ObjectIsDeleted $refusal) {
            $findings->add(new WriteFinding($at->append('id'), 'object.deleted', $refusal->getMessage(), true));
        } catch (UnexpectedRevision $refusal) {
            $findings->add(new WriteFinding($at->append('expected_revision'), 'object.unexpected_revision', $refusal->getMessage(), true));
        }

        return null;
    }

    /** @throws UnexpectedRevision */
    private function delete(?DataObject $object, ObjectWrite $write, Type $type, Deletion $deletion, Authorship $authorship, JsonPointer $at, WriteFindings $findings): ?DataObject
    {
        if ($object === null) {
            $findings->add(new WriteFinding($at->append('id'), 'object.not_found', \sprintf('There is no object "%s" of the type "%s".', $write->id->value, $write->type->value), false));

            return null;
        }

        $before = $object->revision;
        $object->delete($authorship, $write->expected);

        if ($object->revision !== $before) {
            $deletion->delete($type, $object);
        }

        return $object;
    }

    private function addKept(ObjectWrites $writes, Deletion $deletion, WriteFindings $findings): void
    {
        if (\count($this->deleteTogether->kept($deletion, $deletion->keys())) === 0) {
            return;
        }

        // One by one, to say which of the deletions each of them is in the way of.
        foreach ($writes as $index => $write) {
            if ($write->content !== null || !$deletion->deletes($write->type, $write->id)) {
                continue;
            }

            if ($findings->isFull()) {
                return;
            }

            foreach ($this->deleteTogether->kept($deletion, $this->deleteTogether->with($deletion, $write->type, $write->id)) as $referrers) {
                $findings->add(new WriteFinding(self::at($index, $write)->append('id'), 'object.referenced', $referrers->message(), true, $referrers));
            }
        }
    }

    /**
     * As they were sent. What the deletions take along or clear comes with the first of them.
     *
     * @param array<int, ChangedObject> $objects by the place of the write
     */
    private function inOrder(ObjectWrites $writes, array $objects, Deletion $deletion, Authorship $authorship): ChangedObjects
    {
        $named = new ChangedObjects(...$objects)->keys();
        $others = iterator_to_array($this->deleteTogether->changed($deletion, $authorship, $named), false);
        $changed = [];

        foreach ($writes as $index => $write) {
            $changed[] = $objects[$index];

            if ($write->content === null) {
                array_push($changed, ...$others);
                $others = [];
            }
        }

        return new ChangedObjects(...$changed);
    }

    /** Somebody else was faster each time, so the look before the save did not find all of them. */
    private static function refusedBySave(ObjectWrites $writes, ValueTaken $refusal): WritesRefused
    {
        $findings = new WriteFindings();

        foreach ($writes as $index => $write) {
            if ($write->type->value === $refusal->by->type->value && $write->id->value === $refusal->by->id->value) {
                foreach ($refusal->values as $value) {
                    $findings->add(self::taken($index, $write, $value->finding(), $value, true));
                }
            }
        }

        return new WritesRefused($findings);
    }

    private static function taken(int $index, ObjectWrite $write, MappingError $finding, TakenValue $value, bool $isOfTheStore): WriteFinding
    {
        return new WriteFinding(self::at($index, $write)->append('content')->join($finding->pointer), $finding->code, $finding->message, $isOfTheStore, holder: $value->holder);
    }

    private static function at(int $index, ObjectWrite $write): JsonPointer
    {
        return JsonPointer::fromSegments(['writes', $index, $write->content === null ? 'delete' : 'put']);
    }

    /** @throws WritesRefused */
    private static function refuse(WriteFindings $findings): void
    {
        if (\count($findings) > 0) {
            throw new WritesRefused($findings);
        }
    }
}
