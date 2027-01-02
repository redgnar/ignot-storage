<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\RestoringRefused;
use App\Application\Objects\ListParameters;
use App\Application\Objects\RestoreFinding;
use App\Application\PageSize;
use App\Application\Types\Exception\ValuesShared;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;

final class SearchUniqueAndRestoringTest extends ObjectsConformanceTestCase
{
    public function testWhatIsWrittenTogetherIsFound(): void
    {
        // GIVEN
        $this->defineBoth(true);
        $this->writeTogether($this->connection, self::writes(self::unit(1, 'Łódź'), self::unit(2, 'Żółw'), self::letter(1, 'Łódź', 1), self::letter(2, 'Żółw', 2)));

        // WHEN
        $this->writeTogether($this->connection, self::writes(self::unit(3, 'Łódź nowa'), self::unit(2, 'Gęś'), self::letter(2, 'Gęś', 3), \sprintf('{"delete": {"type": "unit", "id": "%s"}}', self::id(1))));

        // THEN
        self::assertSame([[3], [], [2], [2]], [$this->everywhere('unit', 'lodz'), $this->everywhere('unit', 'zolw'), $this->everywhere('unit', 'GES'), $this->everywhere('letter', 'ges')]);
    }

    public function testWhatComesBackIsFoundByTheDefinitionOfNow(): void
    {
        // GIVEN
        $this->defineBoth(false);
        $this->writeTogether($this->connection, self::writes(self::unit(1, 'Łódź'), self::letter(1, 'Żółw', 1), self::letter(2, 'Gęś', 1)));
        $this->delete($this->connection, 'unit', 1);
        $this->changeType(self::unitType(true));
        $this->changeType(self::letterType(true, [['name']]));

        // WHEN
        $this->restoring('unit', 1, 1, withDeleted: true);

        // THEN
        self::assertSame([[1], [1], [2]], [$this->everywhere('unit', 'lodz'), $this->everywhere('letter', 'zolw'), $this->everywhere('letter', 'ges')]);

        // WHEN
        $this->delete($this->connection, 'unit', 1);
        $this->changeType(self::letterType(false, [['name']]));
        $this->restoring('unit', 1, 1, withDeleted: true);
        $this->delete($this->connection, 'unit', 1);
        $this->write($this->connection, 'unit', 1, self::content('Lublin'), restore: true);

        // THEN
        self::assertSame([[], [1]], [$this->everywhere('unit', 'lodz'), $this->everywhere('unit', 'lublin')]);
    }

    public function testAValueThatCameToBeUniqueSinceRefusesTheWholeGroup(): void
    {
        // GIVEN
        $this->defineBoth(true);
        $this->writeTogether($this->connection, self::writes(self::unit(1, 'Łódź'), self::unit(2, 'Gęś'), self::letter(1, 'Żółw', 1), self::letter(2, 'Gęś', 1)));
        $this->delete($this->connection, 'unit', 1);
        $this->write($this->connection, 'letter', 3, self::letterContent('Żółw', 2));
        $this->changeType(self::letterType(true, [['name']]));

        try {
            // WHEN
            $this->restoring('unit', 1, 1, withDeleted: true);
            self::fail('It was restored.');
        } catch (RestoringRefused $refusal) {
            // THEN
            self::assertSame([self::id(1) . ' /name ' . self::id(3)], array_map(static fn(RestoreFinding $one): string => $one->key->id->value . ' ' . $one->error->pointer->toString() . ' ' . $one->holder?->value, iterator_to_array($refusal->findings, false)));
        }

        self::assertSame([[], [3]], [$this->everywhere('unit', 'lodz'), $this->everywhere('letter', 'zolw')]);
    }

    public function testAFieldBecomesUniqueAndSearchableAtOnceOrNeither(): void
    {
        // GIVEN
        $this->defineBoth(false);
        $this->writeTogether($this->connection, self::writes(self::unit(1, 'Łódź'), self::letter(1, 'Gęś', 1), self::letter(2, 'Gęś', 1)));

        try {
            // WHEN
            $this->changeType(self::letterType(true, [['name']]));
            self::fail('It was changed.');
        } catch (ValuesShared) {
            // THEN
            self::assertSame([], $this->differences());
        }

        // WHEN
        $this->write($this->connection, 'letter', 2, self::letterContent('Żółw', 1));
        $this->changeType(self::letterType(true, [['name']]));

        // THEN
        self::assertSame([[1], [2]], [$this->everywhere('letter', 'ges'), $this->everywhere('letter', 'zolw')]);
    }

    private function defineBoth(bool $searchable): void
    {
        $this->define('unit', self::unitFields($searchable), versioned: true);
        $this->define('letter', self::letterFields($searchable), versioned: true);
    }

    private static function unitType(bool $searchable): TypeDefinition
    {
        return self::definitionOf('unit', self::unitFields($searchable), versioned: true);
    }

    /** @param list<list<string>> $unique */
    private static function letterType(bool $searchable, array $unique): TypeDefinition
    {
        return self::definitionOf('letter', self::letterFields($searchable), versioned: true, unique: $unique);
    }

    /** @return list<array<string, mixed>> */
    private static function unitFields(bool $searchable): array
    {
        $text = ['kind' => 'text', 'max_length' => 99, 'searchable' => $searchable];

        return [
            ['name' => 'name'] + $text,
            ['name' => 'place', 'kind' => 'structure', 'fields' => [['name' => 'city', 'classification' => 'public', 'description' => 'A field.'] + $text]],
            ['name' => 'words', 'kind' => 'list', 'of' => $text],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function letterFields(bool $searchable): array
    {
        return [
            ['name' => 'name', 'kind' => 'text', 'max_length' => 99, 'filterable' => true, 'searchable' => $searchable],
            ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => 'cascade', 'required' => true],
        ];
    }

    private static function writes(string ...$writes): string
    {
        return \sprintf('{"writes": [%s]}', implode(', ', $writes));
    }

    private static function unit(int $number, string $text): string
    {
        return \sprintf('{"put": {"type": "unit", "id": "%s", "content": %s}}', self::id($number), self::content($text));
    }

    private static function letter(int $number, string $text, int $unit): string
    {
        return \sprintf('{"put": {"type": "letter", "id": "%s", "content": %s}}', self::id($number), self::letterContent($text, $unit));
    }

    private static function content(string $text): string
    {
        return \sprintf('{"name": "%1$s", "place": {"city": "%1$s"}, "words": ["%1$s", "a"]}', $text);
    }

    private static function letterContent(string $text, int $unit): string
    {
        return \sprintf('{"name": "%s", "unit": "%s"}', $text, self::id($unit));
    }

    /** @return list<int> who has the text in every field that is searched in */
    private function everywhere(string $type, string $text): array
    {
        $filter = \sprintf($type === 'unit' ? "name contains '%1\$s' and place.city contains '%1\$s' and words contains '%1\$s'" : "name contains '%1\$s'", $text);
        $numbers = [];

        foreach ($this->listObjects()($this->everybody(), new TypeName($type), new ListParameters('', $filter, '', '', new PageSize(50)))->objects as $object) {
            $numbers[] = (int) substr($object->view->id->value, -12);
        }

        return $numbers;
    }
}
