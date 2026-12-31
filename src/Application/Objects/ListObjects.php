<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Types\TypeName;

final readonly class ListObjects
{
    public function __construct(private GetType $getType, private SelectionParser $selections, private ReadSelection $read) {}

    /**
     * @throws TypeNotFound
     * @throws TypeChangedMeanwhile
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    public function __invoke(TypeName $typeName, ListParameters $parameters): ObjectPage
    {
        try {
            return $this->attempt($typeName, $parameters);
        } catch (TypeChangedMeanwhile) {
            // The new version is there already, and the next change is far away.
            return $this->attempt($typeName, $parameters);
        }
    }

    /**
     * @throws TypeNotFound
     * @throws TypeChangedMeanwhile
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    private function attempt(TypeName $typeName, ListParameters $parameters): ObjectPage
    {
        $type = ($this->getType)($typeName);
        $request = $parameters->against($type, $this->selections);
        $page = ($this->read)(ObjectQuery::page($type, $request->fieldsToRead(), $request->filter, $request->sort, $parameters->size, $request->after), $request->shown);
        $last = $page->last();

        return new ObjectPage(
            $page,
            $last !== null && $page->more ? PageCursor::write($request->sort, $last->view, $type->version->major) : null,
        );
    }
}
