<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Access\Exception\ProfileNotFound;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\DefinitionChange;
use App\Application\Types\Port\DefinitionJournal;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Objects\CallerIdentity;

final readonly class DeleteProfile
{
    public function __construct(private WriteTransaction $transaction, private ProfileRepository $profiles, private DefinitionJournal $journal) {}

    /**
     * Every token that was issued for it ends too.
     *
     * @throws ProfileNotFound so that a mistyped name does not look like access that was taken away
     * @throws WriteInterrupted
     */
    public function __invoke(ProfileName $name, ?CallerIdentity $by = null): void
    {
        if (!$this->transaction->run(fn(): bool => $this->profiles->remove($name))) {
            throw ProfileNotFound::named($name);
        }

        $this->journal->tell(DefinitionChange::ProfileDeleted, $name, $by);
    }
}
