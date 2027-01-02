<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Access\AffectedProfiles;
use App\Application\Access\FindAffectedProfiles;
use App\Application\Objects\Port\ChangeReader;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\Exception\ValuesShared;
use App\Application\Types\Port\DefinitionJournal;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\Port\GrowingTables;
use App\Application\Types\Port\TypeIndexes;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Signature;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeNeedsMigration;
use App\Domain\Types\Exception\UnexpectedVersion;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Psr\Clock\ClockInterface;

final readonly class ChangeType
{
    public function __construct(
        private GetType $getType,
        private DefinitionLock $lock,
        private TypeRepository $types,
        private ReferencedTypes $referencedTypes,
        private ChangeReader $changes,
        private GrowingTables $tables,
        private TypeIndexes $indexes,
        private FindAffectedProfiles $affectedProfiles,
        private ClockInterface $clock,
        private DefinitionJournal $journal,
    ) {}

    /**
     * Repeating it changes nothing, or finishes what was interrupted.
     *
     * @return AffectedProfiles what they begin to show is known only when the definition is another one
     *
     * @throws TypeNotFound
     * @throws DefinitionNotValid
     * @throws UnexpectedVersion
     * @throws TypeNeedsMigration
     * @throws ValuesShared
     * @throws DefinitionLockTaken
     */
    public function __invoke(TypeName $name, TypeDefinition $definition, ?ExpectedVersion $expected = null, ?CallerIdentity $by = null): AffectedProfiles
    {
        // What is refused anyway does not wait for others.
        ($this->getType)($name)->change($definition, $this->clock->now(), $expected);
        $affected = new AffectedProfiles();
        $isAnother = false;

        $this->lock->holdForLong(function () use ($name, $definition, $expected, $by, &$affected, &$isAnother): void {
            $type = ($this->getType)($name);
            $former = $type->definition;
            $beginnings = $type->beginnings;
            $major = $type->version->major;
            $keepsFiles = $type->keepsFiles();
            $type->change($definition, $this->clock->now(), $expected);

            $isAnother = !$former->equals($definition);

            if ($isAnother) {
                $this->referencedTypes->check($definition);
                $this->referencedTypes->checkDependents($definition);
            }

            $this->indexes->refuseSharedValues($definition, $major);
            $growth = new TypeGrowth($former, $definition, $major, $this->changes->newest($type), $keepsFiles);
            // In this order the definition never names a column or a table that is not there. An interrupted change to
            // another definition may have taken an index of this one, so all of it is done for the same one too.
            $this->tables->prepare($growth);

            try {
                $this->indexes->build($definition, $major);
            } catch (ValuesShared $refusal) {
                // What was built already would refuse objects that the definition allows, and what made room for it is missed.
                $this->indexes->dropOthers($former, $major);
                $this->tables->prepare(new TypeGrowth($former, $former, $major, $growth->since, $keepsFiles));
                $this->indexes->build($former, $major);

                throw $refusal;
            }

            if ($isAnother) {
                $this->tables->switch($growth, fn() => $this->types->save($type, new Signature($by, $this->clock->now())));
            }

            $this->tables->finish($definition, $major);
            $this->indexes->dropOthers($definition, $major);
            $affected = ($this->affectedProfiles)($former, $definition, new FieldSuccession(), $beginnings, $type->beginnings);
        });

        if ($isAnother) {
            $this->journal->tell(DefinitionChange::TypeChanged, $name, $by);
        }

        return $affected;
    }
}
