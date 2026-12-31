<?php

declare(strict_types=1);

namespace App\Application\Migrations;

final readonly class FindingCount
{
    /**
     * @param string $field its path in the new definition, empty for the object as a whole
     * @param int $objects how many have it, and not how often
     */
    public function __construct(public string $field, public string $code, public int $objects) {}
}
