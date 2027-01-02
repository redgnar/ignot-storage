<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Definitions\Apply\ApplyPlan;
use App\Application\Definitions\Apply\PlanDirectory;
use App\Application\Definitions\Apply\RunningMigration;
use App\Application\Definitions\Apply\StorePlan;
use App\Application\Definitions\Apply\TriedMigration;
use App\Application\Definitions\Apply\TryMigrations;
use App\Application\Definitions\Apply\TypeToMigrate;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Application\Definitions\Exception\MigrationDoesNotPass;
use App\Application\Definitions\Exception\MigrationStopped;
use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\StoreAddress;
use App\Domain\Types\Exception\ValueNotValid;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:definitions:apply', 'Makes the types and profiles of a running store those of a directory')]
final readonly class ApplyDefinitionsCommand
{
    private const int NOTHING_LEFT = 0;

    private const int SOMETHING_TO_DO = 1;

    private const int IN_THE_WAY = 2;

    public function __construct(private PlanDirectory $planDirectory, private ApplyPlan $applyPlan, private TryMigrations $tryMigrations, private int $secondsBetweenLooks = 5) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Where the files are')]
        string $directory,
        #[Option('The management door of the store, such as https://store.internal. Its key is read from APPLICATION_KEY')]
        string $store = '',
        #[Option('Changes nothing. Ends with 0 when there is nothing to do, 1 when there is, and 2 when something is in the way')]
        bool $check = false,
        #[Option('Does not ask first')]
        bool $yes = false,
        #[Option('Does migrations too, and waits for each. Without it, the command stops before the first one', name: 'with-migrations')]
        bool $withMigrations = false,
    ): int {
        try {
            $address = new StoreAddress($store);
            $plan = ($this->planDirectory)($address, new DirectoryPath($directory));
            StorePlanText::write($io, $plan);

            if (\count($plan->findings) > 0) {
                return self::IN_THE_WAY;
            }

            if (\count($plan->steps) === 0) {
                return self::NOTHING_LEFT;
            }

            if ($check) {
                return $this->try($io, $address, $plan) ? self::SOMETHING_TO_DO : self::IN_THE_WAY;
            }

            if (!$yes && !$io->confirm('Do this?', false)) {
                $io->writeln('Nothing was done.');

                return self::SOMETHING_TO_DO;
            }

            $said = null;

            foreach (($this->applyPlan)($address, $plan) as $news) {
                if ($news instanceof TypeToMigrate && !$withMigrations) {
                    $io->writeln(\sprintf('Stopped before this, which keeps everybody from writing the type until it is over: %s. With --with-migrations it is done.', StorePlanText::of($news)));

                    return self::SOMETHING_TO_DO;
                }

                // How many are copied is another number each time.
                $about = $news instanceof RunningMigration ? $news->state->value . $news->obstacle : null;

                if ($about === null || $about !== $said) {
                    $io->writeln(StorePlanText::news($news));
                }

                $said = $about;

                if ($news instanceof RunningMigration && !$news->isSwitched()) {
                    sleep($this->secondsBetweenLooks);
                }
            }

            $left = ($this->planDirectory)($address, new DirectoryPath($directory));
        } catch (DirectoryNotUsable|MigrationDoesNotPass|MigrationStopped|StoreHasChanged|StoreNotReached|StoreRefused|ValueNotValid $failure) {
            $io->getErrorStyle()->writeln(StorePlanText::plain($failure->getMessage()));

            return self::IN_THE_WAY;
        }

        if (\count($left->steps) + \count($left->findings) > 0) {
            $io->writeln('Every step was made, and this is still there. When the tables of a type were changed by hand, app:types:check says what is wrong with them.');
            StorePlanText::write($io, $left);

            return self::IN_THE_WAY;
        }

        $io->writeln('Done.');

        return self::NOTHING_LEFT;
    }

    /**
     * @return bool whether everything that could be tried passes
     *
     * @throws StoreHasChanged
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    private function try(SymfonyStyle $io, StoreAddress $address, StorePlan $plan): bool
    {
        $passes = true;

        foreach (($this->tryMigrations)($address, $plan) as $tried) {
            $passes = $passes && !($tried instanceof TriedMigration && !$tried->passes());
            $io->writeln($tried instanceof TriedMigration ? StorePlanText::news($tried) : 'Not tried, because other steps come first: ' . StorePlanText::of($tried));
        }

        return $passes;
    }
}
