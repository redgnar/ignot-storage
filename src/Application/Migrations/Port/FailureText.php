<?php

declare(strict_types=1);

namespace App\Application\Migrations\Port;

/** Says why something broke off, without the values of objects that a message of the database can have. */
interface FailureText
{
    public function of(\Exception $failure): string;
}
