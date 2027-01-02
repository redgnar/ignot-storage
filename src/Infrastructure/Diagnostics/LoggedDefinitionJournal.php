<?php

declare(strict_types=1);

namespace App\Infrastructure\Diagnostics;

use App\Application\Types\DefinitionChange;
use App\Application\Types\Port\DefinitionJournal;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\TypeName;
use Psr\Log\LoggerInterface;

final readonly class LoggedDefinitionJournal implements DefinitionJournal
{
    public function __construct(private LoggerInterface $logger) {}

    public function tell(DefinitionChange $change, TypeName|ProfileName $of, ?CallerIdentity $by): void
    {
        try {
            $this->logger->info('Definitions: {change}, {name}. By: {by}.', ['change' => $change->value, 'name' => $of->value, 'by' => $by->value ?? 'not known']);
        } catch (\Throwable) {
            // The change is kept, whether there is a line or not.
        }
    }
}
