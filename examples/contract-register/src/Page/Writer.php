<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Caller;
use Symfony\Component\HttpFoundation\Request;

/** The employee somebody says to be. Nothing proves it. */
final readonly class Writer
{
    public const string COOKIE = 'employee';

    private const string PREFIX = 'employee/';

    /** @throws NotEverythingShown */
    public static function of(Request $request): ?Caller
    {
        $chosen = ChosenReader::in($request);

        return match ($chosen?->profile->showsEverything()) {
            null => null,
            true => new Caller($chosen->actor()),
            false => throw new NotEverythingShown(),
        };
    }

    /**
     * @throws NobodyChosen
     * @throws NotEverythingShown
     */
    public static function needed(Request $request): Caller
    {
        return self::of($request) ?? throw new NobodyChosen();
    }

    /** @return string the id of the employee, and the identity itself when it is no employee, such as that of a command */
    public static function idIn(string $identity): string
    {
        return str_starts_with($identity, self::PREFIX) ? substr($identity, \strlen(self::PREFIX)) : $identity;
    }
}
