<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;

/** What the files of a directory say, as far as it can be understood. */
final readonly class FilesRead
{
    /**
     * @param array<string, ProfileDocument> $profiles by their names
     * @param list<string> $unread what a file is about that cannot be read
     * @param array<string, bool> $about every file by its path
     */
    public function __construct(public WantedTypes $types, public array $profiles, public DefinitionFindings $findings, public array $unread, private array $about) {}

    public function isAbout(TypeName|ProfileName $name): bool
    {
        return isset($this->about[DefinitionPath::of($name)->value]);
    }
}
