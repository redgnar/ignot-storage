<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Field\FieldPath;
use Ingot\Error\ErrorReport;

/** What a migration makes of one object: its new content, or everything that is wrong with it. */
final readonly class MigratedObject
{
    /** @var list<FieldPath> of the new definition, that have no value, although there was one that did not fit or that they are computed from */
    public array $emptied;

    /**
     * @param ObjectContent|null $content null when it does not pass
     * @param int $bytes how long its document is
     */
    public function __construct(public ?ObjectContent $content, public ErrorReport $findings, public int $bytes, FieldPath ...$emptied)
    {
        $this->emptied = array_values($emptied);
    }
}
