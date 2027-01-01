<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Types\CheckTypes;
use App\Application\Types\TablesProblem;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:types:check', 'Compares the tables of every type with its definition, names the migrations that wait for somebody, and changes nothing')]
final readonly class CheckTypesCommand
{
    public function __construct(private CheckTypes $checkTypes) {}

    public function __invoke(OutputInterface $output): int
    {
        $types = $found = $blocked = 0;

        foreach (($this->checkTypes)() as $type) {
            ++$types;

            if ($type->blocked !== null) {
                ++$blocked;
                $output->writeln(\sprintf('%s: the migration %s is blocked, and nobody can write until it goes on or is abandoned: %s', $type->name->value, $type->blocked->id->value, $type->blocked->obstacle ?? ''));
            }

            if ($type->findings === null) {
                $output->writeln(\sprintf('%s: not checked, because a type is being changed', $type->name->value));

                continue;
            }

            foreach ($type->findings as $finding) {
                ++$found;
                $output->writeln(\sprintf('%s: %s: %s', $type->name->value, self::title($finding->problem), $finding->place));
            }
        }

        $output->writeln(\sprintf('Types: %d, differences: %d, blocked migrations: %d', $types, $found, $blocked));

        return $found + $blocked === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    private static function title(TablesProblem $problem): string
    {
        return match ($problem) {
            TablesProblem::NotDefined => 'its creation was broken off',
            TablesProblem::Missing => 'missing',
            TablesProblem::Left => 'left over',
            TablesProblem::Different => 'different',
            TablesProblem::Unfinished => 'not finished',
        };
    }
}
