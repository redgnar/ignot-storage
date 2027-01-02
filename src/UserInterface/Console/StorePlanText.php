<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Definitions\Apply\DifferenceText;
use App\Application\Definitions\Apply\ProfileToSave;
use App\Application\Definitions\Apply\StepToDo;
use App\Application\Definitions\Apply\StorePlan;
use App\Application\Definitions\Apply\TypeToChange;
use App\Application\Definitions\Apply\TypeToDefine;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/** A plan for somebody who decides whether it is done. */
final readonly class StorePlanText
{
    public static function write(OutputInterface $output, StorePlan $plan): void
    {
        foreach ($plan->steps as $step) {
            $output->writeln(self::of($step));

            if ($step instanceof TypeToChange) {
                foreach ($step->differences as $difference) {
                    $output->writeln('  ' . self::difference($difference));
                }

                self::names($output, '  profiles that open nothing of it afterwards, or show more', $step->profiles);
            }
        }

        self::names($output, 'The store keeps its lookups of', $plan->keptLookups);
        self::names($output, 'The store loses lookups, because these do not go with the fields any more, of', $plan->lostLookups);
        self::names($output, 'Types without a file, which stay', $plan->onlyTypes);
        self::names($output, 'Profiles without a file, which stay', $plan->onlyProfiles);

        foreach ($plan->findings as $finding) {
            $output->writeln(self::plain(trim(\sprintf('%s %s', $finding->file->value, $finding->error->pointer->toString())) . ': ' . $finding->error->message));
        }

        $output->writeln(match (true) {
            \count($plan->findings) > 0 => 'This is in the way, and nothing can be done.',
            \count($plan->steps) === 0 => 'There is nothing to do.',
            default => \sprintf('Steps: %d', \count($plan->steps)),
        });
    }

    public static function of(StepToDo $step): string
    {
        return match (true) {
            $step instanceof TypeToDefine => 'define the type ' . $step->name->value,
            $step instanceof TypeToChange => \sprintf('change the type %s, which is at %s', $step->name->value, $step->expected->value->toString()),
            $step instanceof ProfileToSave => \sprintf('%s the profile %s', $step->expected->value === 0 ? 'create' : 'replace', $step->name->value),
            default => throw new \LogicException(\sprintf('No words for "%s".', $step::class)),
        };
    }

    /** What others have written must not be taken for the markup of the console. */
    public static function plain(string $text): string
    {
        return OutputFormatter::escape($text);
    }

    private static function difference(DifferenceText $difference): string
    {
        return self::plain($difference->value);
    }

    /** @param iterable<TypeName|ProfileName> $names */
    private static function names(OutputInterface $output, string $what, iterable $names): void
    {
        $texts = [];

        foreach ($names as $name) {
            $texts[] = $name->value;
        }

        if ($texts !== []) {
            $output->writeln($what . ': ' . implode(', ', $texts));
        }
    }
}
