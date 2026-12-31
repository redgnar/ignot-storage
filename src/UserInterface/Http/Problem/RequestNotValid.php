<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Problem;

final class RequestNotValid extends \RuntimeException
{
    /** @param list<array{parameter?: string, header?: string, part?: string, code: string, message: string}> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The request is not valid.');
    }
}
