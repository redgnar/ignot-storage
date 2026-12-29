<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Application\Objects\ListFinding;

final class ListNotValid extends \RuntimeException
{
    /** @var list<ListFinding> */
    public readonly array $findings;

    public function __construct(ListFinding ...$findings)
    {
        parent::__construct('The query is not valid.');
        $this->findings = array_values($findings);
    }
}
