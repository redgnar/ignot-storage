<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\ChangesNotReadable;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Access\FileScope;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeName;
use PHPUnit\Framework\Attributes\DataProvider;

final class VisibleTypesTest extends AccessTestCase
{
    public function testATypeComesWithTheRowsOfItsFilterAndTheValuesOfTheToken(): void
    {
        // GIVEN
        $reader = Readers::with(['contract' => 'unit == given.unit', 'unit' => []], ['unit' => self::UNIT]);

        // WHEN
        $contract = $this->visible()->find($reader, new TypeName('contract'));
        $unit = $this->visible()->find($reader, new TypeName('unit'));

        // THEN
        self::assertInstanceOf(FieldComparison::class, $contract->rows);
        self::assertSame(['unit', self::UNIT], [$contract->rows->field->path(), $contract->rows->value->toJson()]);
        self::assertNull($unit->rows);
        self::assertTrue($contract->knows(new TypeName('unit')));
        self::assertFalse($contract->knows(new TypeName('profile')));
    }

    public function testATypeWithoutARuleIsRefusedLikeOneThatNeverWas(): void
    {
        // GIVEN
        $reader = Readers::ofAll('contract', 'gone');

        foreach (['unit', 'gone', 'never'] as $name) {
            foreach ($this->ways() as $way) {
                try {
                    // WHEN
                    $way($reader, new TypeName($name));
                    self::fail('The type was found.');
                } catch (TypeNotFound $refusal) {
                    // THEN
                    self::assertSame(\sprintf('There is no type "%s".', $name), $refusal->getMessage());
                }
            }
        }

        self::assertNull($this->visible()->see($reader, new GetType($this->types)(new TypeName('unit'))));
        self::assertNotNull($this->visible()->see($reader, new GetType($this->types)(new TypeName('contract'))));
    }

    /** @param class-string<\Throwable> $refusal */
    #[DataProvider('unfit')]
    public function testWhatCannotBeDecidedIsClosedOnEveryWay(Reader $reader, string $refusal): void
    {
        foreach ([...$this->ways(), fn(Reader $reader, TypeName $name): mixed => $this->visible()->see($reader, new GetType($this->types)($name))] as $way) {
            try {
                // WHEN
                $way($reader, new TypeName('contract'));
                self::fail('The type was opened.');
            } catch (TypeNotReadable|AccessTokenRefused $exception) {
                // THEN
                self::assertInstanceOf($refusal, $exception);
            }
        }
    }

    /** @return iterable<string, array{Reader, class-string<\Throwable>}> */
    public static function unfit(): iterable
    {
        yield 'a field is masked' => [Readers::with(['contract' => ['fields' => ['note' => 'mask']]]), TypeNotReadable::class];
        yield 'a classification has no rule' => [Readers::with(['contract' => ['classifications' => ['internal' => 'show']]]), TypeNotReadable::class];
        yield 'the filter names a field that is gone' => [Readers::with(['contract' => 'colour == 1']), TypeNotReadable::class];
        yield 'the filter has a value its field cannot have now' => [Readers::with(['contract' => 'number == 100']), TypeNotReadable::class];
        yield 'the filter is none' => [Readers::with(['contract' => 'number ==']), TypeNotReadable::class];
        yield 'a value does not fit' => [Readers::with(['contract' => 'number == given.n'], ['n' => 100]), AccessTokenRefused::class];
        yield 'a value of another kind' => [Readers::with(['contract' => 'number == given.n'], ['n' => 'a']), AccessTokenRefused::class];
        yield 'a value is missing' => [Readers::with(['contract' => 'number == given.n'], ['m' => 1]), AccessTokenRefused::class];
    }

    public function testTheLimitOfAFieldIsStillAValueOfAToken(): void
    {
        self::assertNotNull($this->visible()->find(Readers::with(['contract' => 'number == given.n'], ['n' => 99]), new TypeName('contract'))->rows);
    }

    public function testChangesAreForWhoeverReachesEveryObject(): void
    {
        // GIVEN
        self::assertSame('contract', $this->visible()->withChanges(Readers::ofAll('contract'), new TypeName('contract'))->definition->name->value);

        // THEN
        $this->expectException(ChangesNotReadable::class);

        // WHEN
        $this->visible()->withChanges(Readers::with(['contract' => 'number == 1']), new TypeName('contract'));
    }

    public function testOnlyAVersionedTypeHasRevisions(): void
    {
        // THEN
        $this->expectException(TypeNotVersioned::class);

        // WHEN
        $this->visible()->versioned(Readers::ofAll('contract'), new TypeName('contract'));
    }

    public function testATokenForOneFileOpensNoType(): void
    {
        // GIVEN
        $reader = Readers::with(['contract' => []], only: new FileScope(new TypeName('contract'), new ObjectId(self::UNIT), new FieldPath('scan')));
        $contract = new TypeName('contract');
        $refused = 0;

        // WHEN
        foreach ([
            fn(): mixed => $this->visible()->find($reader, $contract),
            fn(): mixed => $this->visible()->versioned($reader, $contract),
            fn(): mixed => $this->visible()->withChanges($reader, $contract),
            fn(): mixed => $this->visible()->see($reader, new GetType($this->types)($contract)),
            static fn(): mixed => $reader->types(),
        ] as $way) {
            try {
                $way();
            } catch (TokenForOneFile) {
                ++$refused;
            }
        }

        // THEN
        self::assertSame(5, $refused);
        self::assertSame('contract', $this->visible()->withFiles($reader, $contract)->type->definition->name->value);
    }

    /** @return list<\Closure(Reader, TypeName): mixed> each that takes a name */
    private function ways(): array
    {
        return [$this->visible()->find(...), $this->visible()->versioned(...), $this->visible()->withChanges(...), $this->visible()->withFiles(...)];
    }

    private function visible(): VisibleTypes
    {
        return new VisibleTypes(new GetType($this->types));
    }
}
