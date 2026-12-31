<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Access\VisibleTypes;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Types\TypeName;

final readonly class ShowType
{
    public function __construct(private VisibleTypes $types) {}

    /**
     * @return VisibleType whose definition can name types it does not know
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function __invoke(Reader $reader, TypeName $name): VisibleType
    {
        return $this->types->find($reader, $name);
    }
}
