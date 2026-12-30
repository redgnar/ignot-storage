<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Application\Objects\QueryFinding;

final class QueryNotValid extends \RuntimeException
{
    /** @var list<QueryFinding> */
    public readonly array $findings;

    public function __construct(QueryFinding ...$findings)
    {
        parent::__construct('The query is not valid.');
        $this->findings = array_values($findings);
    }
}
