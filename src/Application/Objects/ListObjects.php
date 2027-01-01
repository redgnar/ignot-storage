<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Types\TypeName;

final readonly class ListObjects
{
    public function __construct(private VisibleTypes $types, private SelectionParser $selections, private ReadSelection $read) {}

    /**
     * @throws TypeNotFound
     * @throws TypeChangedMeanwhile
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    public function __invoke(Reader $reader, TypeName $typeName, ListParameters $parameters): ObjectPage
    {
        try {
            return $this->attempt($reader, $typeName, $parameters);
        } catch (TypeChangedMeanwhile) {
            // The new version is there already, and the next change is far away.
            return $this->attempt($reader, $typeName, $parameters);
        }
    }

    /**
     * @throws TypeNotFound
     * @throws TypeChangedMeanwhile
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    private function attempt(Reader $reader, TypeName $typeName, ListParameters $parameters): ObjectPage
    {
        $type = $this->types->find($reader, $typeName);
        $request = $parameters->against($reader, $type, $this->selections);
        $page = ($this->read)(ObjectQuery::page($type, $request->fieldsToRead(), $request->filter, $request->sort, $parameters->size, $request->after), $request->shown);
        $last = $page->last();

        return new ObjectPage(
            $page,
            $last !== null && $page->more ? PageCursor::write($request->sort, $last->view, $type->type->version->major) : null,
        );
    }
}
