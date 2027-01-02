<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions;

use App\Application\Definitions\DefinedNames;
use App\Application\Definitions\DefinitionsCursor;
use App\Application\Definitions\DefinitionsPage;
use App\Application\Definitions\GetDefinitions;
use App\Application\Definitions\StoredMigration;
use App\Application\Definitions\StoredProfile;
use App\Application\Definitions\StoredType;
use App\Application\PageSize;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Migrations\Migrations;
use App\Domain\Migrations\Steps;
use App\Domain\Migrations\WatchedChanges;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use App\Tests\Application\Access\AccessTestCase;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use PHPUnit\Framework\Attributes\TestWith;

/** There are the types contract and unit already. */
final class GetDefinitionsTest extends AccessTestCase
{
    private const string FIELD = '{"name": "name", "kind": "text", "classification": "public", "description": "%s"}';

    /** @var list<array{Migration, MigrationRequest}> those of the type unit, the newest first */
    private array $done = [];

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

    public function testOnlyMigrationsThatWereSwitchedComeAlongTheOldestFirst(): void
    {
        // GIVEN
        $definition = '{"name":"unit","description":"%s","fields":[{"kind":"text","name":"name","classification":"public","description":"Its name."}]}';

        foreach (['First.', 'Given up.', 'Second.', 'Not over.'] as $number => $description) {
            $migration = Migration::of(new MigrationId(\sprintf('0195c1a2-7b3e-7f10-9c44-00000000000%d', $number)), new TypeName('unit'), TypeVersion::first(), $this->clock->now());

            if ($description === 'Given up.') {
                $migration->abandon($this->clock->now());
            } elseif ($description !== 'Not over.') {
                $migration->begin(0, WatchedChanges::none());
                $migration->finishCopying();
                $migration->switchOver($this->clock->now());
            }

            $request = new MigrationRequest(new TypeDefinitionParser()->parse(\sprintf($definition, $description)), new Steps(), false);
            $this->done = [[$migration, $request], ...$this->done];
        }

        $type = $this->types->find(new TypeName('unit')) ?? self::fail('It is there.');
        $type->beginMigration($this->done[0][0]->id);
        $this->types->save($type);

        // WHEN
        [$found] = [...$this->page(1, 'types/contract')->definitions];

        // THEN
        self::assertInstanceOf(StoredType::class, $found);
        self::assertTrue($found->isMigrating);
        self::assertSame(
            array_map(static fn(string $description): array => ['1.0', \sprintf($definition, 'A unit.'), \sprintf('{"definition":%s,"steps":[]}', \sprintf($definition, $description))], ['First.', 'Second.']),
            array_map(static fn(StoredMigration $one): array => [$one->version->toString(), $one->from->text, $one->request->text], iterator_to_array($found->migrations)),
        );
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
        $migrations->method('ofType')->willReturnCallback(fn(Type $type): Migrations => new Migrations(...$type->definition->name->value === 'unit' ? array_column($this->done, 0) : []));
        $migrations->method('requestOf')->willReturnCallback(fn(Migration $one): MigrationRequest => array_find($this->done, static fn(array $done): bool => $done[0] === $one)[1] ?? self::fail('It was asked for.'));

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
