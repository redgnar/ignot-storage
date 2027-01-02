<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions\Fake;

use App\Application\Definitions\Apply\StepsToDo;
use App\Application\Definitions\Apply\StepToDo;
use App\Application\Definitions\Apply\StorePlan;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionFindings;
use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Port\RemoteStore;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\ProfileNames;
use App\Application\Definitions\SentFiles;
use App\Application\Definitions\StoreAddress;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;

/** Has a plan ready, and writes down what it was asked to do. */
final class PlannedStore implements RemoteStore, RemoteStores
{
    /** @var list<string> */
    public array $done = [];

    public ?SentFiles $files = null;

    /** @param string $changed the name of what somebody else changes before its step */
    public function __construct(private readonly StorePlan $plan, private readonly string $changed = '') {}

    public static function with(StepToDo ...$steps): self
    {
        return new self(self::planned(new StepsToDo(...$steps)));
    }

    public static function inTheWay(DefinitionFinding ...$findings): self
    {
        return new self(self::planned(new StepsToDo(), new DefinitionFindings(...$findings)));
    }

    public static function planned(StepsToDo $steps, DefinitionFindings $findings = new DefinitionFindings()): StorePlan
    {
        return new StorePlan($steps, new TypeNames(new TypeName('unit')), new TypeNames(), new TypeNames(new TypeName('payroll')), new ProfileNames(new ProfileName('old')), $findings);
    }

    public function at(StoreAddress $address): RemoteStore
    {
        return $this;
    }

    public function definitions(): \Generator
    {
        throw new \LogicException('Nobody asked for the definitions.');
    }

    public function plan(SentFiles $files): StorePlan
    {
        $this->files = $files;

        return $this->plan;
    }

    public function define(TypeName $name, DefinitionJson $definition): void
    {
        $this->note($name->value, $definition, '');
    }

    public function change(TypeName $name, DefinitionJson $definition, ExpectedVersion $expected): void
    {
        $this->note($name->value, $definition, $expected->value->toString());
    }

    public function save(ProfileName $name, DefinitionJson $profile, ExpectedRevision $expected): void
    {
        $this->note($name->value, $profile, (string) $expected->value);
    }

    private function note(string $name, DefinitionJson $sent, string $expected): void
    {
        if ($name === $this->changed) {
            throw StoreHasChanged::before('PUT ' . $name);
        }

        $this->done[] = trim(\sprintf('%s %s %s', $name, $sent->text, $expected));
    }
}
