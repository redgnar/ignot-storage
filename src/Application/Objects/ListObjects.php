<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ListNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Types\TypeName;

final readonly class ListObjects
{
    public function __construct(private GetType $getType, private ObjectReader $objects) {}

    /**
     * @throws TypeNotFound
     * @throws ListNotValid
     * @throws ReadInterrupted
     */
    public function __invoke(TypeName $typeName, ListParameters $parameters): ObjectPage
    {
        $type = ($this->getType)($typeName);
        $request = $parameters->against($type->definition->fields);
        $found = $this->objects->read(ObjectQuery::page($type, $request->read(), $request->filter, $request->sort, $parameters->size, $request->after));
        $page = $found->first($parameters->size);
        $last = $page->last();

        return new ObjectPage(
            $page,
            $request->shown,
            $last !== null && \count($found) > \count($page) ? PageCursor::write($request->sort, $last) : null,
        );
    }
}
