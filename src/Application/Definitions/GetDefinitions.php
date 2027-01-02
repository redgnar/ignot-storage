<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Access\Port\ProfileCatalogue;
use App\Application\PageSize;
use App\Application\Types\Port\TypeCatalogue;
use App\Application\Types\SearchWords;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;

/** Everything that is defined, as it can be sent back. */
final readonly class GetDefinitions
{
    /** A page that has reached it is full, whatever its size. */
    public const int MAX_BYTES = 1024 * 1024;

    public function __construct(
        private TypeCatalogue $typeCatalogue,
        private TypeRepository $types,
        private ProfileCatalogue $profileCatalogue,
        private ProfileRepository $profiles,
        private TypeDefinitionParser $parser,
        private AccessDocuments $documents,
    ) {}

    public function __invoke(PageSize $size, ?DefinitionsCursor $cursor): DefinitionsPage
    {
        $page = [];
        $bytes = 0;

        foreach ($this->after($cursor?->after) as $definition) {
            if (\count($page) === $size->value || $bytes >= self::MAX_BYTES) {
                return new DefinitionsPage(new StoredDefinitions(...$page), DefinitionsCursor::at($page[\count($page) - 1]));
            }

            $page[] = $definition;
            $bytes += \strlen(($definition instanceof StoredType ? $definition->definition : $definition->profile)->text);
        }

        return new DefinitionsPage(new StoredDefinitions(...$page), null);
    }

    /** @return \Generator<int, StoredType|StoredProfile> */
    private function after(TypeName|ProfileName|null $after): \Generator
    {
        if (!$after instanceof ProfileName) {
            yield from $this->typesAfter($after);
            $after = null;
        }

        yield from $this->profilesAfter($after);
    }

    /** @return \Generator<int, StoredType> */
    private function typesAfter(?TypeName $after): \Generator
    {
        $size = new PageSize(PageSize::MAX);

        do {
            $found = $this->typeCatalogue->search(SearchWords::in(''), $size, $after, null);

            foreach ($found->first($size) as $summary) {
                $after = $summary->name;
                $type = $this->types->find($after);

                if ($type?->isActive() === true) {
                    yield new StoredType($after, $type->version, new DefinitionJson($this->parser->write($type->definition)));
                }
            }
        } while (\count($found) > $size->value);
    }

    /** @return \Generator<int, StoredProfile> */
    private function profilesAfter(?ProfileName $after): \Generator
    {
        $size = new PageSize(PageSize::MAX);

        do {
            $found = $this->profileCatalogue->list($size, $after);

            foreach ($found->first($size) as $summary) {
                $after = $summary->name;
                $profile = $this->profiles->find($after);

                if ($profile !== null) {
                    yield new StoredProfile($after, new DefinitionJson($this->documents->write($profile)));
                }
            }
        } while (\count($found) > $size->value);
    }
}
