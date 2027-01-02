<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\VisibleTypes;
use App\Application\Access\WritableType;
use App\Application\Access\WritableTypes;
use App\Application\Objects\Filter\EveryFilter;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Access\FileScope;
use App\Domain\Access\WriteAction;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeName;
use PHPUnit\Framework\Attributes\DataProvider;

final class WritableTypesTest extends AccessTestCase
{
    /**
     * @param array<string, mixed> $rule
     * @param list<string> $may
     * @param list<string> $writable of "unit", "number", "place", "place.city" and "place.plan"
     */
    #[DataProvider('rules')]
    public function testOnlyWhatARuleSaysCanBeWritten(array $rule, array $may, array $writable, ?string $writesAs = 'billing/anna'): void
    {
        // WHEN
        $type = $this->find($rule, $writesAs);

        // THEN
        self::assertSame($may, array_column(array_filter(WriteAction::cases(), $type->may(...)), 'value'));
        self::assertSame($writable, array_values(array_filter(['unit', 'number', 'place', 'place.city', 'place.plan'], static fn(string $path): bool => $type->isWritable(new FieldPath($path)))));
        self::assertFalse($type->isWritable(new FieldPath('gone')));
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: list<string>, 2: list<string>, 3?: string|null}> */
    public static function rules(): iterable
    {
        $write = ['classifications' => ['public' => 'write']];

        yield 'a rule that says nothing of writing' => [['classifications' => ['public' => 'show']], [], []];
        yield 'everything' => [$write + ['fields' => ['clauses' => 'show'], 'may' => ['create' => (object) [], 'change' => (object) [], 'delete' => (object) []]], ['create', 'change', 'delete'], ['unit', 'number', 'place', 'place.city', 'place.plan']];
        yield 'a token that writes nothing' => [$write + ['may' => ['create' => (object) [], 'change' => (object) [], 'delete' => (object) []]], [], [], null];
        yield 'fields without an action' => [$write, [], []];
        yield 'deleting changes no field' => [$write + ['may' => ['delete' => (object) []]], ['delete'], []];
        yield 'a part is not more than the whole' => [$write + ['fields' => ['place' => 'show', 'unit' => 'mask'], 'may' => ['change' => (object) []]], ['change'], ['number']];
        yield 'a part is less than the whole' => [$write + ['fields' => ['place.plan' => 'show'], 'may' => ['change' => (object) []]], ['change'], ['unit', 'number', 'place', 'place.city']];
        yield 'a part of a list is hidden' => [$write + ['fields' => ['clauses.level' => 'hide'], 'may' => ['change' => (object) [], 'delete' => (object) []]], ['delete'], []];
        yield 'a filter names a field that is gone' => [$write + ['may' => ['change' => ['filter' => 'gone == 1'], 'create' => (object) []]], ['create'], ['unit', 'number', 'place', 'place.city', 'place.plan']];
        yield 'a filter is compared with a value that does not fit' => [$write + ['may' => ['change' => ['filter' => 'number == given.number'], 'delete' => (object) []]], ['delete'], []];
    }

    public function testAConditionIsThatOfTheTypeAndThatOfTheAction(): void
    {
        // GIVEN
        $type = $this->find(['filter' => 'number > 1', 'classifications' => ['public' => 'write'], 'may' => ['change' => ['filter' => 'number < 9'], 'delete' => (object) []]]);

        // THEN
        self::assertInstanceOf(EveryFilter::class, $type->reachedBy(WriteAction::Change)->rows);
        self::assertSame($type->visible->rows, $type->reachedBy(WriteAction::Delete)->rows);

        // THEN
        $this->expectException(\LogicException::class);

        // WHEN
        $type->reachedBy(WriteAction::Create);
    }

    public function testWithoutAnyFilterEveryObjectMeetsTheCondition(): void
    {
        self::assertNull($this->find(['classifications' => ['public' => 'write'], 'may' => ['change' => (object) []]])->reachedBy(WriteAction::Change)->rows);
    }

    public function testATypeWithoutARuleIsNotThere(): void
    {
        // THEN
        $this->expectException(TypeNotFound::class);

        // WHEN
        $this->types()->find(Readers::with(['contract' => []], writesAs: 'billing'), new TypeName('unit'));
    }

    public function testATokenForOneFileWritesNothing(): void
    {
        // GIVEN
        $reader = Readers::with(['contract' => ['classifications' => ['public' => 'write'], 'may' => ['change' => (object) []]]], only: new FileScope(new TypeName('contract'), new ObjectId(self::UNIT), new FieldPath('scan')), writesAs: 'billing');

        // THEN
        $this->expectException(TokenForOneFile::class);

        // WHEN
        $this->types()->find($reader, new TypeName('contract'));
    }

    /** @param array<string, mixed> $rule */
    private function find(array $rule, ?string $writesAs = 'billing/anna'): WritableType
    {
        return $this->types()->find(Readers::with(['contract' => $rule], ['number' => 'many'], writesAs: $writesAs), new TypeName('contract'));
    }

    private function types(): WritableTypes
    {
        $getType = new GetType($this->types);

        return new WritableTypes(new VisibleTypes($getType), $getType);
    }
}
