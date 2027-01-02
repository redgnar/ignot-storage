<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Definitions\Apply\ApplyPlan;
use App\Application\Definitions\Apply\PlanDirectory;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\DirectoryNotUsable;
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

    public function __construct(private PlanDirectory $planDirectory, private ApplyPlan $applyPlan) {}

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
                return self::SOMETHING_TO_DO;
            }

            if (!$yes && !$io->confirm('Do this?', false)) {
                $io->writeln('Nothing was done.');

                return self::SOMETHING_TO_DO;
            }

            foreach (($this->applyPlan)($address, $plan) as $step) {
                $io->writeln('now: ' . StorePlanText::of($step));
            }
        } catch (DirectoryNotUsable|StoreHasChanged|StoreNotReached|StoreRefused|ValueNotValid $failure) {
            $io->getErrorStyle()->writeln(StorePlanText::plain($failure->getMessage()));

            return self::IN_THE_WAY;
        }

        $io->writeln('Done.');

        return self::NOTHING_LEFT;
    }
}
