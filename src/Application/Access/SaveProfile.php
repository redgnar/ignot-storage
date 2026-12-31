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

final readonly class SaveProfile
{
    public function __construct(private CheckProfile $checkProfile, private WriteTransaction $transaction, private ProfileRepository $profiles) {}

    /**
     * @return bool whether it is new
     *
     * @throws ProfileNotValid with everything that is wrong
     * @throws WriteInterrupted
     */
    public function __invoke(ProfileName $name, ProfileDocument $document): bool
    {
        $findings = ProfileRules::check($document)->merge(($this->checkProfile)($document));

        if (!$findings->isEmpty()) {
            throw new ProfileNotValid($findings);
        }

        $profile = $document->named($name);

        return $this->transaction->run(function () use ($profile): bool {
            $new = $this->profiles->find($profile->name) === null;
            $this->profiles->save($profile);

            return $new;
        });
    }
}
