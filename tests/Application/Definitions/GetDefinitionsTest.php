<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions;

use App\Application\Definitions\DefinedNames;
use App\Application\Definitions\DefinitionsCursor;
use App\Application\Definitions\DefinitionsPage;
use App\Application\Definitions\GetDefinitions;
use App\Application\Definitions\StoredProfile;
use App\Application\Definitions\StoredType;
use App\Application\PageSize;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\Migrations;
use App\Domain\Types\TypeDefinitionParser;
use App\Tests\Application\Access\AccessTestCase;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use PHPUnit\Framework\Attributes\TestWith;

/** There are the types contract and unit already. */
final class GetDefinitionsTest extends AccessTestCase
{
    private const string FIELD = '{"name": "name", "kind": "text", "classification": "public", "description": "%s"}';

    /** @param list<string> $expected */
    #[TestWith([3, ['types/contract', 'types/unit', 'profiles/auditor'], 'profiles/auditor'])]
    #[TestWith([4, ['types/contract', 'types/unit', 'profiles/auditor', 'profiles/contract'], null])]
    #[TestWith([1, ['types/contract', 'types/unit', 'profiles/auditor', 'profiles/contract'], null, true])]
    public function testAllTypesComeBeforeAllProfiles(int $size, array $expected, ?string $next, bool $followed = false): void
    {
        // GIVEN
        $this->define('{"name": "half", "description": "Nobody finished it.", "fields": [' . \sprintf(self::FIELD, 'A name.') . ']}', false);

        foreach (['contract', 'auditor'] as $name) {
            $this->save($name, '{"description": "A.", "types": {"unit": {}}}');
        }

        // WHEN
        $page = $this->page($size, null);
        $found = self::named($page);

        while ($followed && $page->next !== null) {
            $page = $this->page($size, $page->next->toString());
            array_push($found, ...self::named($page));
        }

        // THEN
        self::assertSame([$expected, $next], [$found, $page->next?->toString()]);
    }

    public function testEachIsWhatCanBeSentBack(): void
    {
        // GIVEN
        $this->save('auditor', $profile = '{"description":"Ä/b","types":{"unit":{"fields":{"name":"show"}}}}');

        // WHEN
        [$type, $saved] = [...$this->page(2, 'types/contract')->definitions];

        // THEN
        self::assertInstanceOf(StoredType::class, $type);
        self::assertInstanceOf(StoredProfile::class, $saved);
        self::assertSame(['1.0', '{"name":"unit","description":"A unit.","fields":[{"kind":"text","name":"name","classification":"public","description":"Its name."}]}'], [$type->version->toString(), $type->definition->text]);
        self::assertSame($profile, $saved->profile->text);
    }

    public function testAPageOfLargeDefinitionsEndsEarlier(): void
    {
        // GIVEN
        foreach (['x_a', 'x_b', 'x_c', 'x_d', 'x_e', 'x_f', 'x_g', 'x_h'] as $name) {
            $fields = array_map(static fn(int $number): string => str_replace('"name": "name"', '"name": "field_' . $number . '"', \sprintf(self::FIELD, str_repeat('ż', 1000))), range(1, 100));
            $this->define(\sprintf('{"name": "%s", "description": "A.", "fields": [%s]}', $name, implode(',', $fields)));
        }

        // THEN
        $page = $this->page(100, 'types/unit');
        self::assertSame(['types/x_a', 'types/x_b', 'types/x_c', 'types/x_d', 'types/x_e', 'types/x_f'], self::named($page));
        self::assertSame('types/x_f', $page->next?->toString());
        self::assertSame(['types/x_g', 'types/x_h'], self::named($this->page(100, 'types/x_f')));
    }

    private function page(int $size, ?string $cursor): DefinitionsPage
    {
        $migrations = self::createStub(MigrationRepository::class);
        $migrations->method('ofType')->willReturn(new Migrations());

        return new GetDefinitions(
            new DefinedNames(new InMemoryCatalogue(['contract', 'half', 'unit', 'x_a', 'x_b', 'x_c', 'x_d', 'x_e', 'x_f', 'x_g', 'x_h']), $this->profiles),
            $this->types,
            $this->profiles,
            new TypeDefinitionParser(),
            new AccessDocuments(),
            $migrations,
            new MigrationDocuments(new TypeDefinitionParser()),
        )(new PageSize($size), $cursor === null ? null : DefinitionsCursor::parse($cursor));
    }

    /** @return list<string> */
    private static function named(DefinitionsPage $page): array
    {
        return array_map(static fn(StoredType|StoredProfile $one): string => DefinitionsCursor::at($one)->toString(), iterator_to_array($page->definitions, false));
    }
}
