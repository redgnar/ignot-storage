<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Diagnostics\NoteRun;
use App\Application\Diagnostics\StoreCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** Every command that has to be run regularly leaves the time of its run behind, also one that broke off. */
#[AsEventListener]
final readonly class NoteRunListener
{
    public function __construct(private NoteRun $noteRun) {}

    public function __invoke(ConsoleTerminateEvent $event): void
    {
        $command = StoreCommand::tryFrom($event->getCommand()?->getName() ?? '');

        if ($command !== null && $event->getExitCode() !== Command::INVALID && !$event->getInput()->hasParameterOption(['--help', '-h'], true)) {
            ($this->noteRun)($command, $event->getExitCode() !== Command::SUCCESS);
        }
    }
}
