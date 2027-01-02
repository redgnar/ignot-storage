<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access\Issuer;

use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use Psr\Log\LoggerInterface;

/** One line for each change of who is believed. */
final readonly class IssuerChangeLog
{
    public function __construct(private LoggerInterface $changes) {}

    public function saved(IssuerName $name, RevisionNumber $revision, CallerIdentity $by): void
    {
        $this->write('Issuer {issuer} saved by {caller}, now at revision {revision}.', ['issuer' => $name->value, 'caller' => $by->value, 'revision' => $revision->value]);
    }

    public function deleted(IssuerName $name, CallerIdentity $by): void
    {
        $this->write('Issuer {issuer} deleted by {caller}.', ['issuer' => $name->value, 'caller' => $by->value]);
    }

    /** @param array<string, string|int> $about */
    private function write(string $line, array $about): void
    {
        try {
            $this->changes->info($line, $about);
        } catch (\Throwable) {
            // The change is made, whatever became of the line.
        }
    }
}
