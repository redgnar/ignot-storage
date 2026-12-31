<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\ObjectId;
use ContractRegister\Store\Reading;
use ContractRegister\Store\ReadingProfile;
use ContractRegister\Store\WhoReads;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class ChosenReader implements WhoReads
{
    public const string PROFILE = 'profile';

    /** For a route that reads for the pages themselves, whatever was chosen. */
    public const array FOR_THE_PAGES = ['reads_everything' => true];

    public function __construct(private RequestStack $requests) {}

    /** @throws NobodyChosen */
    public function current(): Reading
    {
        // A command serves nobody who could have chosen.
        $forThePages = ($this->requests->getMainRequest()?->attributes->getBoolean('reads_everything') ?? true);
        $chosen = $this->chosen();

        return $forThePages
            ? new Reading(ReadingProfile::Everything, $chosen->employee ?? '')
            : $chosen ?? throw new NobodyChosen();
    }

    public function chosen(): ?Reading
    {
        $request = $this->requests->getMainRequest();

        return $request === null ? null : self::in($request);
    }

    public static function in(Request $request): ?Reading
    {
        $employee = $request->cookies->getString(Writer::COOKIE);
        $profile = ReadingProfile::tryFrom($request->cookies->getString(self::PROFILE));

        return $profile !== null && ObjectId::isValid($employee) ? new Reading($profile, $employee) : null;
    }
}
