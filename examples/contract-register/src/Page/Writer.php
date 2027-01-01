<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Caller;
use ContractRegister\Store\ObjectId;
use Symfony\Component\HttpFoundation\Request;

/** The employee somebody says to be. Nothing proves it. */
final readonly class Writer
{
    public const string COOKIE = 'employee';

    private const string PREFIX = 'employee/';

    public static function of(Request $request): ?Caller
    {
        $id = $request->cookies->getString(self::COOKIE);

        return ObjectId::isValid($id) ? new Caller(self::PREFIX . $id) : null;
    }

    /** @throws NobodyChosen */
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
