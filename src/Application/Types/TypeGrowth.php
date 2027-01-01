<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;

/** A type on its way from one definition to another that every one of its objects fits. */
final readonly class TypeGrowth
{
    /**
     * @param ChangeNumber|null $since the newest change of an object before it began, null when there was none
     * @param bool $keepsFiles whether files of a former version may be there
     */
    public function __construct(
        public TypeDefinition $former,
        public TypeDefinition $new,
        public MajorVersion $major,
        public ?ChangeNumber $since,
        public bool $keepsFiles = false,
    ) {}
}
