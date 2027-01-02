<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\Exception\ValuesShared;
use App\Application\Types\Port\DefinitionJournal;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\Port\GrowingTables;
use App\Application\Types\Port\TypeIndexes;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Signature;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\UnexpectedVersion;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Psr\Clock\ClockInterface;

final readonly class ChangeLookups
{
    public function __construct(
        private GetType $getType,
        private TypeDefinitionParser $parser,
        private DefinitionLock $lock,
        private TypeRepository $types,
        private GrowingTables $tables,
        private TypeIndexes $indexes,
        private ClockInterface $clock,
        private DefinitionJournal $journal,
    ) {}

    /**
     * Repeating it changes nothing, or finishes what was interrupted.
     *
     * @throws TypeNotFound
     * @throws DefinitionNotValid
     * @throws UnexpectedVersion
     * @throws ValuesShared when the index of unique fields was lost, and objects share a value since
     * @throws DefinitionLockTaken
     */
    public function __invoke(TypeName $name, SentLookups $sent, ?ExpectedVersion $expected = null, ?CallerIdentity $by = null): void
    {
        // What is refused anyway does not wait for others.
        $this->parser->parseLookups(($this->getType)($name)->definition, $sent->json);

        $areOthers = false;
        $this->lock->holdForLong(function () use ($name, $sent, $expected, $by, &$areOthers): void {
            $type = ($this->getType)($name);
            $former = $type->definition;
            $type->useLookups($this->parser->parseLookups($type->definition, $sent->json), $expected);
            // An interrupted change of the type may have left a column that no index can have.
            $this->tables->prepare(new TypeGrowth($type->definition, $type->definition, $type->version->major, null, $type->keepsFiles()));
            // In this order the definition never names a lookup that has no index.
            $this->indexes->build($type->definition, $type->version->major);
            $areOthers = !$former->equals($type->definition);
            $this->types->save($type, $areOthers ? new Signature($by, $this->clock->now()) : null);
            $this->indexes->dropOthers($type->definition, $type->version->major);
        });

        if ($areOthers) {
            $this->journal->tell(DefinitionChange::LookupsChanged, $name, $by);
        }
    }
}
