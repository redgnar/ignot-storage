<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;

/** A unique index refused the content of an object. Who has the values can be asked after the transaction, because PostgreSQL has ended it. */
final class ValuesMet extends \RuntimeException
{
    public function __construct(public readonly Type $type, public readonly ObjectId $id, public readonly ObjectContent $content)
    {
        parent::__construct(\sprintf('The object "%s" has a value that another one has.', $id->value));
    }
}
