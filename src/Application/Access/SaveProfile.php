<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Access\ProfileRules;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\RevisionNumber;

final readonly class SaveProfile
{
    public function __construct(private CheckProfile $checkProfile, private WriteTransaction $transaction, private ProfileRepository $profiles) {}

    /**
     * The same profile changes nothing, whatever revision was expected: it may be sent again.
     *
     * @throws ProfileNotValid with everything that is wrong
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(ProfileName $name, ProfileDocument $document, ?ExpectedRevision $expected = null): SavedProfile
    {
        $versions = $this->checkProfile->versions($document);
        $findings = ProfileRules::check($document)->merge(($this->checkProfile)($document));

        if (!$findings->isEmpty()) {
            throw new ProfileNotValid($findings);
        }

        return $this->transaction->run(function () use ($name, $document, $versions, $expected): SavedProfile {
            $replaced = $this->profiles->replaced($name);
            $profile = $document->named($name, $versions, $replaced?->revision->next() ?? new RevisionNumber(1));

            if ($replaced?->saysTheSameAs($profile) === true) {
                return new SavedProfile(false, $replaced->revision);
            }

            $expected?->check($replaced?->revision);
            $replaced === null ? $this->profiles->add($profile) : $this->profiles->save($profile);

            return new SavedProfile($replaced === null, $profile->revision);
        });
    }
}
