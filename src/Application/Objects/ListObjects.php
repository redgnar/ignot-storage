<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;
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
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    public function __invoke(TypeName $typeName, ListParameters $parameters): ObjectPage
    {
        $type = ($this->getType)($typeName);
        $request = $parameters->against($type->definition->fields);
        $page = $this->objects->read(ObjectQuery::page($type, $request->read(), $request->filter, $request->sort, $parameters->size, $request->after));
        $last = $page->last();

        return new ObjectPage(
            $page,
            $request->shown,
            $last !== null && $page->more ? PageCursor::write($request->sort, $last) : null,
        );
    }
}
