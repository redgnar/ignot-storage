<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\ChangesNotReadable;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\RefusalReason;
use App\Application\Access\VisibleType;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Objects\LocatedField;
use App\Application\Objects\PointingField;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Access\FileScope;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\TypeName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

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

        self::assertNull($this->visible()->through(Readers::ofAll('unit'), $this->pointing()));
        self::assertNotNull($this->visible()->through($reader, $this->pointing()));
    }

    /** @param array<string, mixed> $rule */
    #[TestWith([['fields' => ['unit' => 'hide']]])]
    #[TestWith([['fields' => ['unit' => 'mask']]])]
    #[TestWith([['fields' => ['unit' => 'hide'], 'filter' => 'colour == 1']])]
    #[TestWith([['classifications' => ['internal' => 'show']]])]
    public function testNothingIsReachedThroughAReferenceThatIsNotShown(array $rule): void
    {
        self::assertNull($this->visible()->through(Readers::with(['contract' => $rule]), $this->pointing()));
    }

    public function testATypeHasOnlyWhatItsRuleShows(): void
    {
        // GIVEN
        $hidden = ['number', 'scan', 'place', 'clauses', 'photos', 'tags'];
        $reader = Readers::with(['contract' => ['filter' => 'number == 1', 'fields' => ['note' => 'mask'] + array_fill_keys($hidden, 'hide')]]);

        foreach ([...$this->ways(), fn(Reader $reader): mixed => $this->visible()->through($reader, $this->pointing())] as $way) {
            // WHEN
            try {
                $type = $way($reader, new TypeName('contract'));
            } catch (TypeNotVersioned|ChangesNotReadable) {
                continue;
            }

            // THEN
            self::assertInstanceOf(VisibleType::class, $type);
            [$unit, $note] = iterator_to_array($type->type->definition->fields);
            self::assertSame(['unit', 'note', 2], [$unit->name->value, $note->name->value, \count($type->type->definition->fields)]);
            self::assertInstanceOf(MaskedField::class, $note);
            self::assertInstanceOf(FieldComparison::class, $type->rows);
        }
    }

    /** @param class-string<\Throwable> $refusal */
    #[DataProvider('unfit')]
    public function testWhatCannotBeDecidedIsClosedOnEveryWay(Reader $reader, string $refusal): void
    {
        foreach ($this->ways() as $way) {
            try {
                // WHEN
                $way($reader, new TypeName('contract'));
                self::fail('The type was opened.');
            } catch (TypeNotReadable|AccessTokenRefused $exception) {
                // THEN
                self::assertInstanceOf($refusal, $exception);
                self::assertSame(['reader', $refusal === TypeNotReadable::class ? RefusalReason::TypeNotReadable : RefusalReason::ValueUnfit], [$exception->profile?->value, $exception->reason]);
            }
        }
    }

    /**
     * A refusal would name the type, and so tell that it points here.
     *
     * @param array<string, mixed> $rule
     */
    #[TestWith([['fields' => ['colour' => 'hide']]])]
    #[TestWith([['filter' => 'colour == 1']])]
    public function testAReferenceThroughATypeThatIsClosedIsNotThere(array $rule): void
    {
        self::assertNull($this->visible()->through(Readers::with(['contract' => $rule]), $this->pointing()));
    }

    /** @return iterable<string, array{Reader, class-string<\Throwable>}> */
    public static function unfit(): iterable
    {
        yield 'nothing is shown' => [Readers::with(['contract' => ['classifications' => ['internal' => 'show']]]), TypeNotReadable::class];
        foreach (['colour', 'place.street', 'clauses.text', 'number.a'] as $path) {
            foreach (['hide', 'mask', 'show'] as $word) {
                yield \sprintf('a rule to %s "%s", which is gone', $word, $path) => [Readers::with(['contract' => ['fields' => [$path => $word]]]), TypeNotReadable::class];
            }
        }

        yield 'the filter names a field that is gone' => [Readers::with(['contract' => 'colour == 1']), TypeNotReadable::class];
        yield 'the filter has a value its field cannot have now' => [Readers::with(['contract' => 'number == 100']), TypeNotReadable::class];
        yield 'the filter is none' => [Readers::with(['contract' => 'number ==']), TypeNotReadable::class];
        yield 'a value does not fit' => [Readers::with(['contract' => 'number == given.n'], ['n' => 100]), AccessTokenRefused::class];
        yield 'a value of another kind' => [Readers::with(['contract' => 'number == given.n'], ['n' => 'a']), AccessTokenRefused::class];
        yield 'a value is missing' => [Readers::with(['contract' => 'number == given.n'], ['m' => 1]), AccessTokenRefused::class];
    }

    public function testARuleForAnyFieldThatIsThereFits(): void
    {
        // GIVEN
        $rules = array_fill_keys(['unit', 'number', 'note', 'scan', 'place', 'place.city', 'place.plan', 'clauses', 'clauses.level', 'photos', 'tags'], 'show');

        // THEN
        self::assertCount(8, $this->visible()->find(Readers::with(['contract' => ['fields' => $rules]]), new TypeName('contract'))->type->definition->fields);
    }

    public function testTheLimitOfAFieldIsStillAValueOfAToken(): void
    {
        self::assertNotNull($this->visible()->find(Readers::with(['contract' => 'number == given.n'], ['n' => 99]), new TypeName('contract'))->rows);
    }

    public function testChangesAreForWhoeverReachesEveryObject(): void
    {
        // GIVEN
        self::assertSame('contract', $this->visible()->withChanges(Readers::ofAll('contract'), new TypeName('contract'))->type->definition->name->value);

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
            fn(): mixed => $this->visible()->through($reader, $this->pointing()),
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

    /** The unit of a contract. */
    private function pointing(): PointingField
    {
        $contract = new GetType($this->types)(new TypeName('contract'));
        $unit = LocatedField::find($contract->definition->fields, 'unit');
        self::assertInstanceOf(LocatedField::class, $unit);

        return new PointingField($contract, $unit, OnDelete::Refuse);
    }

    private function visible(): VisibleTypes
    {
        return new VisibleTypes(new GetType($this->types));
    }
}
