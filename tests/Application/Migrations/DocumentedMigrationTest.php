<?php

declare(strict_types=1);

namespace App\Tests\Application\Migrations;

use App\Application\Migrations\DryRunReport;
use App\Application\Migrations\Formula\FormulaCheck;
use App\Application\Migrations\Formula\FormulaParser;
use App\Application\Migrations\TryMigration;
use App\Domain\Migrations\ComputingCost;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Document\StepDocument;
use App\Domain\Migrations\FormulaText;
use App\Domain\Migrations\KindCast;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Types\Field\Field;
use App\Domain\Types\TypeDefinitionParser;
use App\Tests\Domain\Migrations\MigrationTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class DocumentedMigrationTest extends MigrationTestCase
{
    public function testTheDocumentedExampleIsAccepted(): void
    {
        // GIVEN
        $former = self::definition(['phone' => self::TEXT, 'first_name' => self::TEXT, 'last_name' => self::TEXT, 'size' => self::TEXT, 'legacy_code' => self::TEXT], ['name' => 'counterparty']);
        self::assertSame(1, preg_match('/```json\n(.+?)```/s', self::section('Migrating a type'), $example));

        // WHEN
        $plan = MigrationPlan::of($former, new MigrationDocuments(new TypeDefinitionParser())->parse($example[1]), new FormulaParser());

        // THEN
        self::assertSame('{"phone_number":"1","full_name":"Anna Nowak","size":12}', self::apply($plan, '{"phone":"1","first_name":"Anna","last_name":"Nowak","size":"12","legacy_code":"x"}')->content?->toJson());
    }

    public function testTheDocumentListsTheStepsTheFunctionsAndTheKinds(): void
    {
        // WHEN
        preg_match_all('/^\| `(\w+)` \|/m', self::section('Migrating a type'), $steps);
        preg_match_all('/`(\w+)\(/', self::section('Computed values'), $functions);
        preg_match_all('/^\| `(\w+)` \| (`.+?`) \|/m', self::section('Kinds that become others'), $kinds, \PREG_SET_ORDER);
        $documented = [];

        foreach ($kinds as $row) {
            foreach (explode(', ', $row[2]) as $kind) {
                $documented[] = $row[1] . ' to ' . trim($kind, '`');
            }
        }

        $possible = [];

        foreach (KindCast::KINDS as $from => $others) {
            foreach ($others as $to) {
                $possible[] = array_search($from, Field::KINDS, true) . ' to ' . array_search($to, Field::KINDS, true);
            }
        }

        // THEN
        self::assertEqualsCanonicalizing(array_map(static fn(\ReflectionProperty $one): string => $one->name, new \ReflectionClass(StepDocument::class)->getProperties()), $steps[1]);
        self::assertEqualsCanonicalizing(array_keys(FormulaCheck::FUNCTIONS), $functions[1]);
        self::assertEqualsCanonicalizing($possible, $documented);
    }

    #[TestWith(["old.first_name ~ ' ' ~ (old.last_name ?? '')", '"Anna "'])]
    #[TestWith(['old.net * 1.23', null])]
    #[TestWith(["old.closed_on != null ? 'closed' : 'open'", '"open"'])]
    public function testTheDocumentedExpressionsAreAccepted(string $expression, ?string $made): void
    {
        // GIVEN
        $fields = ['first_name' => self::TEXT, 'last_name' => self::TEXT, 'closed_on' => ['kind' => 'date'], 'net' => ['kind' => 'integer']];
        $kind = $made === null ? ['kind' => 'decimal', 'precision' => 9, 'scale' => 2] : self::TEXT;

        // WHEN
        $plan = self::plan($fields, ['made' => $kind] + $fields, [['set' => ['field' => 'made', 'value' => $expression]]]);

        // THEN
        self::assertStringContainsString("\n" . $expression . "\n", self::section('Computed values'));
        self::assertStringStartsWith(\sprintf('{"made":%s,', $made ?? '123'), (string) self::apply($plan, '{"first_name":"Anna","net":100}')->content?->toJson());
    }

    public function testTheLimitsAreTheOnesOfTheCode(): void
    {
        // GIVEN
        $limits = static fn(string $text, int ...$numbers): string => \sprintf($text, ...array_map(static fn(int $number): string => $number < 10_000 ? (string) $number : number_format($number, 0, '', ' '), $numbers));

        // THEN
        self::assertStringContainsString($limits('%s characters, %s parts, %s inside each other', FormulaText::MAX_LENGTH, FormulaCheck::MAX_PARTS, FormulaCheck::MAX_DEPTH), self::section('Computed values'));
        self::assertStringContainsString($limits('through %s MB of text', intdiv(ComputingCost::MAX_BYTES, 1_000_000)), self::section('Computed values'));
        self::assertStringContainsString($limits('It looks at %s objects at most, and stops after %s seconds', TryMigration::MAX_OBJECTS, TryMigration::MAX_SECONDS), self::section('What a dry run says'));
        self::assertStringContainsString($limits('The first %s objects', DryRunReport::NAMED), self::section('What a dry run says'));
        self::assertStringContainsString($limits('its first %s findings', DryRunReport::FINDINGS_OF_ONE), self::section('What a dry run says'));
    }

    /** @param non-empty-string $title */
    private static function section(string $title): string
    {
        $document = file_get_contents(\dirname(__DIR__, 3) . '/docs/type-definition.md');
        self::assertIsString($document);
        self::assertSame(1, preg_match('/^##+ ' . $title . '\n(.+?)(?=^##+ )/sm', $document, $section));

        return $section[1];
    }
}
