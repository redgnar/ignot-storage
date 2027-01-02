<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\PageSize;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;

/** Everything that is defined, as it can be sent back. */
final readonly class GetDefinitions
{
    /** A page that has reached it is full, whatever its size. */
    public const int MAX_BYTES = 1024 * 1024;

    public function __construct(
        private DefinedNames $names,
        private TypeRepository $types,
        private ProfileRepository $profiles,
        private TypeDefinitionParser $parser,
        private AccessDocuments $profileDocuments,
        private MigrationRepository $migrations,
        private MigrationDocuments $documents,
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
            $bytes += $definition instanceof StoredType ? $definition->bytes() : \strlen($definition->profile->text);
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
        foreach ($this->names->types($after) as $name) {
            $type = $this->types->find($name);

            if ($type?->isActive() === true) {
                yield new StoredType($name, $type->version, new DefinitionJson($this->parser->write($type->definition)), $this->switched($type), $type->migration !== null);
            }
        }
    }

    private function switched(Type $type): StoredMigrations
    {
        $switched = array_filter(array_reverse(iterator_to_array($this->migrations->ofType($type))), static fn(Migration $one): bool => $one->state === MigrationState::Switched);

        return new StoredMigrations(...array_map(fn(Migration $one): StoredMigration => new StoredMigration(
            $one->from,
            new DefinitionJson($this->parser->write($this->types->definitionIn($type, $one->from))),
            new DefinitionJson($this->documents->write($this->migrations->requestOf($one))),
        ), $switched));
    }

    /** @return \Generator<int, StoredProfile> */
    private function profilesAfter(?ProfileName $after): \Generator
    {
        foreach ($this->names->profiles($after) as $name) {
            $profile = $this->profiles->find($name);

            if ($profile !== null) {
                yield new StoredProfile($name, $profile->revision, new DefinitionJson($this->profileDocuments->write($profile)));
            }
        }
    }
}
