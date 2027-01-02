<?php

declare(strict_types=1);

namespace App\Tests\Domain\Migrations;

use App\Domain\Migrations\CastStep;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Document\StepDocument;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Migrations\FormulaText;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Migrations\MoveStep;
use App\Domain\Migrations\OnError;
use App\Domain\Migrations\RemoveStep;
use App\Domain\Migrations\RenameStep;
use App\Domain\Migrations\SetStep;
use App\Domain\Migrations\Step;
use App\Domain\Migrations\Steps;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeDefinitionParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class MigrationDocumentsTest extends MigrationTestCase
{
    public function testEveryStepIsRead(): void
    {
        // WHEN
        $request = self::parse(self::sent('[{"rename":{"from":"a","to":"b"}},{"move":{"from":"c","to":"p.c"}},{"set":{"field":"d","value":"1"}},{"cast":{"field":"e"}},{"cast":{"field":"f","on_error":"null"}},{"remove":{"field":"g"}}]'));

        // THEN
        self::assertSame('contract', $request->definition->name->value);
        self::assertCount(6, $request->steps);
        self::assertEquals([
            new RenameStep(new FieldPath('a'), new FieldPath('b')),
            new MoveStep(new FieldPath('c'), new FieldPath('p.c')),
            new SetStep(new FieldPath('d'), new FormulaText('1')),
            new CastStep(new FieldPath('e'), OnError::Reject),
            new CastStep(new FieldPath('f'), OnError::Null),
            new RemoveStep(new FieldPath('g')),
        ], iterator_to_array($request->steps));
    }

    #[TestWith([',"dry_run":true', true])]
    #[TestWith([',"dry_run":false', false])]
    #[TestWith(['', false])]
    public function testItIsTriedOnlyWhenItSaysSo(string $member, bool $expected): void
    {
        self::assertSame($expected, self::parse(\sprintf('{"definition":%s,"steps":[]%s}', json_encode(self::document(['a' => self::TEXT]), \JSON_THROW_ON_ERROR), $member))->dryRun);
    }

    public function testWhatIsWrittenIsReadAsTheSameRequest(): void
    {
        // GIVEN
        $documents = new MigrationDocuments(new TypeDefinitionParser());
        $steps = '[{"rename":{"from":"a","to":"b"}},{"move":{"from":"c","to":"p.c"}},{"set":{"field":"d","value":"\'ż\' ~ old.d"}},{"cast":{"field":"f","on_error":"null"}},{"remove":{"field":"g"}}]';
        $request = self::parse(self::sent($steps, 'false'));

        // WHEN
        $json = $documents->write($request);

        // THEN
        self::assertStringEndsWith(',"steps":' . $steps . '}', $json);
        self::assertEquals($request, $documents->parse($json));
    }

    public function testAStepWithoutADocumentIsNotLostWithoutAWord(): void
    {
        // GIVEN
        $request = new MigrationRequest(new TypeDefinitionParser()->parse(json_encode(self::document(['a' => self::TEXT]), \JSON_THROW_ON_ERROR)), new Steps(new class implements Step {}), false);

        // THEN
        $this->expectExceptionMessage('No document for "App\Domain\Migrations\Step@anonymous');

        // WHEN
        new MigrationDocuments(new TypeDefinitionParser())->write($request);
    }

    public function testALimitWithoutAFractionIsReadAsItIsInADefinition(): void
    {
        // GIVEN
        $definition = '{"name":"contract","description":"A contract.","fields":[{"name":"a","kind":"decimal","precision":3,"scale":1,"min":1.0,"classification":"public","description":"ż"}]}';

        // WHEN
        $request = self::parse(\sprintf('{"definition":%s,"steps":[],"dry_run":true}', $definition));

        // THEN
        self::assertTrue($request->definition->equals(new TypeDefinitionParser()->parse($definition)));
    }

    /** @param array<string, string> $expected */
    #[DataProvider('refused')]
    public function testEveryFindingIsAtItsPlace(string $json, array $expected): void
    {
        try {
            // WHEN
            self::parse($json);
            self::fail('It was accepted.');
        } catch (MigrationNotValid $refusal) {
            // THEN
            self::assertSame($expected, array_intersect_key(self::findings($refusal->findings), $expected) + array_fill_keys(array_keys(self::findings($refusal->findings)), null));
            self::assertSame(\sprintf('The migration is not valid: %d finding(s).', \count($expected)), $refusal->getMessage());
        }
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function refused(): iterable
    {
        yield 'a number beyond what can be kept' => ['{"definition":{"name":"contract","description":"A.","fields":[{"name":"a","kind":"integer","min":1e400}]},"steps":[]}', [
            '/definition definition.number_too_large' => 'A number in it is too large to be kept.',
        ]];
        $one = 'A step is an object with one member: "rename", "move", "set", "cast" or "remove".';

        yield 'steps that are none, or two' => [self::sent('[{},{"remove":{"field":"a"}},{"remove":{"field":"a"},"cast":{"field":"b"}}]'), ['/steps/0 migration.not_one_step' => $one, '/steps/2 migration.not_one_step' => $one]];
        yield 'a definition without anything' => ['{"definition":{},"steps":[{}]}', [
            '/definition/name schema.required' => '"name" is required.',
            '/definition/description schema.required' => '"description" is required.',
            '/definition/fields schema.required' => '"fields" is required.',
            '/steps/0 migration.not_one_step' => $one,
        ]];
        yield 'a definition with a rule broken' => [str_replace('"contract"', '"contract_v1"', self::sent('[]')), ['/definition/name definition.reserved_name' => 'The name of a type cannot contain a version, such as "_v1".']];
        yield 'no definition' => ['{"steps":[],"dry_run":true}', ['/definition schema.required' => 'A migration has the new definition of the type.']];
        yield 'a step twice in one' => [self::sent('[{"remove":{"field":"a"},"remove":{"field":"b"}}]'), ['/steps/0/remove source.repeated_key' => 'It is there more than once.']];
    }

    /** @param list<string> $expected */
    #[TestWith(['{', [' source.malformed_json']])]
    #[TestWith(['[]', [' schema.type']])]
    // Whatever else is wrong, only one of the two was looked at.
    #[TestWith(['{"definition":{},"steps":3,"steps":4}', ['/steps source.repeated_key']])]
    #[TestWith(['{"definition":{"name":"contract","description":"A contract.","fields":[{"name":"a","kind":"decimal","precision":3.0,"scale":1,"classification":"public","description":"A."}]},"steps":[],"dry_run":true}', ['/definition/fields/0/precision mapping.type']])]
    #[TestWith(['{"definition":3,"steps":3,"x":1}', ['/definition schema.type', '/steps schema.type', '/x schema.additionalProperties']])]
    public function testWhatHasAnotherShapeIsRefused(string $json, array $expected): void
    {
        try {
            // WHEN
            self::parse($json);
            self::fail('It was accepted.');
        } catch (MigrationNotValid $refusal) {
            // THEN
            self::assertEqualsCanonicalizing($expected, array_keys(self::findings($refusal->findings)));
        }
    }

    /** @param list<string> $expected */
    #[TestWith(['{"rename":{"from":"a"}}', ['/steps/0/rename/to schema.required']])]
    #[TestWith(['{"remove":{"field":"A"}}', ['/steps/0/remove/field schema.pattern']])]
    #[TestWith(['{"set":{"field":"a","value":""}}', ['/steps/0/set/value schema.minLength']])]
    #[TestWith(['{"cast":{"field":"a","on_error":"skip"}}', ['/steps/0/cast/on_error schema.enum']])]
    #[TestWith(['{"cast":{"field":"a","on_error":null}}', ['/steps/0/cast/on_error schema.enum']])]
    #[TestWith(['{"add":{"field":"a"}}', ['/steps/0/add schema.additionalProperties']])]
    #[TestWith(['{"remove":null}', ['/steps/0/remove schema.type']])]
    public function testAStepOfAnotherShapeIsRefusedWhereItIs(string $step, array $expected): void
    {
        $this->testWhatHasAnotherShapeIsRefused(self::sent('[' . $step . ']'), $expected);
    }

    public function testStepsAreAListWhateverTheirKeys(): void
    {
        // GIVEN
        $step = new RemoveStep(new FieldPath('a'));

        // THEN
        self::assertSame([$step], iterator_to_array(new Steps(...['x' => $step])));
        self::assertSame([$step], new StepDocument(remove: $step)->steps());
        self::assertSame([], new StepDocument()->steps());
    }

    public function testThereIsAMostOfSteps(): void
    {
        // GIVEN
        $steps = static fn(int $count): string => self::sent('[' . implode(',', array_fill(0, $count, '{"remove":{"field":"a"}}')) . ']');

        // THEN
        self::assertCount(Steps::MAX, self::parse($steps(Steps::MAX))->steps);
        $this->testWhatHasAnotherShapeIsRefused($steps(Steps::MAX + 1), ['/steps schema.maxItems']);
    }

    public function testAFormulaHasALimitedLength(): void
    {
        // THEN
        self::assertSame(FormulaText::MAX_LENGTH, mb_strlen(new FormulaText(str_repeat('ż', FormulaText::MAX_LENGTH))->value));

        foreach (['', str_repeat('ż', FormulaText::MAX_LENGTH + 1)] as $wrong) {
            try {
                new FormulaText($wrong);
                self::fail('It was accepted.');
            } catch (ValueNotValid $refusal) {
                self::assertSame('A formula has 1 to 1000 characters.', $refusal->getMessage());
            }
        }
    }

    private static function parse(string $json): MigrationRequest
    {
        return new MigrationDocuments(new TypeDefinitionParser())->parse($json);
    }

    private static function sent(string $steps, string $dryRun = 'true'): string
    {
        return \sprintf('{"definition":%s,"steps":%s,"dry_run":%s}', json_encode(self::document(['a' => self::TEXT]), \JSON_THROW_ON_ERROR), $steps, $dryRun);
    }
}
