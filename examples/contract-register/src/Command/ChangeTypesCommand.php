<?php

declare(strict_types=1);

namespace ContractRegister\Command;

use ContractRegister\Register\TypeChange;
use ContractRegister\Store\Migrations;
use ContractRegister\Store\StoreClient;
use ContractRegister\Store\Trial;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('register:change', 'Make the changes of the types, and wait until they are done. Can be repeated')]
final readonly class ChangeTypesCommand
{
    private const int MICROSECONDS_BETWEEN_LOOKS = 200_000;

    public function __construct(
        private StoreClient $store,
        private Migrations $migrations,
        private string $changesDirectory,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only say what would be done')]
        bool $dryRun = false,
    ): int {
        $changes = TypeChange::all($this->changesDirectory);

        foreach ($changes as $number => $change) {
            $io->section(\sprintf('%s, change %d', $change->type, $number + 1));

            // It refuses a type that is not there, and the question after it would define one.
            $open = $this->migrations->open($change->type);

            if (array_any(\array_slice($changes, $number), fn(TypeChange $one): bool => $one->type === $change->type && $this->store->isDefinedAs($one->definition))) {
                $io->text('It is made already.');
            } elseif ($change->migration === null && $dryRun) {
                $io->text('It would be made in place, at once.');
            } elseif ($change->migration === null) {
                $profiles = $this->store->change($change->type, $change->definition);
                $io->text('It is made in place.');
                $io->text($profiles === [] ? [] : 'Look at what these profiles show now: ' . implode(', ', $profiles));
            } elseif (!$this->migrate($io, $change->type, $change->migration, $open, $dryRun)) {
                return 1;
            }
        }

        return 0;
    }

    /**
     * @param array<mixed> $migration
     * @param string|null $id of the one that was started already
     */
    private function migrate(SymfonyStyle $io, string $type, array $migration, ?string $id, bool $dryRun): bool
    {
        if ($id === null) {
            $trial = $this->migrations->tried($type, $migration);
            self::say($io, $trial);

            if ($dryRun || $trial->failed > 0 || $trial->closed !== []) {
                $io->text($dryRun ? 'Nothing is started.' : 'Nothing is started: correct what is named above first.');

                return $dryRun;
            }

            $id = $this->migrations->start($type, $migration);
        }

        return $this->wait($io, $type, $id);
    }

    private static function say(SymfonyStyle $io, Trial $trial): void
    {
        $io->text(\sprintf('Of %s %d objects, %d would not pass.', $trial->more ? 'the first' : 'all', $trial->lookedAt, $trial->failed));
        $io->listing([
            ...$trial->findings,
            ...array_map(static fn(string $field, int $objects): string => \sprintf('%s would lose its value in %d objects', $field, $objects), array_keys($trial->emptied), $trial->emptied),
            ...array_map(static fn(string $profile): string => \sprintf('the profile %s would open nothing of the type any more', $profile), $trial->closed),
            ...array_map(static fn(string $field): string => 'it would show ' . $field, $trial->opened),
        ]);
    }

    private function wait(SymfonyStyle $io, string $type, string $id): bool
    {
        $said = '';

        while (true) {
            $migration = $this->migrations->one($type, $id);
            $now = $migration->state === 'waiting' ? 'waiting for app:migrations:run of the store' : \sprintf('%s, %d %% of %d objects', $migration->state, $migration->objects === 0 ? 100 : intdiv(100 * $migration->copied, $migration->objects), $migration->objects);
            $now .= $migration->obstacle === null ? '' : ': ' . $migration->obstacle;

            if ($now !== $said) {
                $io->text($said = $now);
            }

            if ($migration->isOver() || $migration->state === 'blocked') {
                return $migration->state === 'switched';
            }

            usleep(self::MICROSECONDS_BETWEEN_LOOKS);
        }
    }
}
