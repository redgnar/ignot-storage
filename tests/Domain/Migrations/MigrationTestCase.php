<?php

declare(strict_types=1);

namespace App\Tests\Domain\Migrations;

use App\Application\Migrations\Formula\FormulaParser;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Migrations\MigratedObject;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use Ingot\Error\ErrorReport;
use PHPUnit\Framework\TestCase;

/**
 * A field is written as its kind alone, or as its members with the kind first.
 *
 * @phpstan-type Described array<string, mixed>
 */
abstract class MigrationTestCase extends TestCase
{
    protected const array TEXT = ['kind' => 'text'];

    protected const array REQUIRED = ['required' => true];

    /**
     * @param array<string, Described> $fields by their names
     * @param array<string, mixed> $members of the type
     *
     * @return array<string, mixed>
     */
    protected static function document(array $fields, array $members = []): array
    {
        return $members + ['name' => 'contract', 'description' => 'A contract.', 'fields' => self::fields($fields)];
    }

    /**
     * @param array<string, Described> $fields
     * @param array<string, mixed> $members
     */
    protected static function definition(array $fields, array $members = []): TypeDefinition
    {
        return new TypeDefinitionParser()->parse(json_encode(self::document($fields, $members), \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, Described> $former
     * @param array<string, Described> $new
     * @param list<array<string, array<string, string>>> $steps
     */
    protected static function plan(array $former, array $new, array $steps): MigrationPlan
    {
        return self::planOf(self::definition($former), self::document($new), $steps);
    }

    /**
     * @param array<string, mixed> $new
     * @param list<array<string, array<string, string>>> $steps
     */
    protected static function planOf(TypeDefinition $former, array $new, array $steps): MigrationPlan
    {
        $request = new MigrationDocuments(new TypeDefinitionParser())->parse(json_encode(['definition' => $new, 'steps' => $steps, 'dry_run' => true], \JSON_THROW_ON_ERROR));

        return MigrationPlan::of($former, $request, new FormulaParser());
    }

    /**
     * @param array<string, Described> $former
     * @param array<string, Described> $new
     * @param list<array<string, array<string, string>>> $steps
     *
     * @return array<string, string> the message of each finding by its pointer and its code
     */
    protected static function refusal(array $former, array $new, array $steps): array
    {
        try {
            self::plan($former, $new, $steps);
        } catch (MigrationNotValid $refusal) {
            return self::findings($refusal->findings);
        }

        return [];
    }

    protected static function apply(MigrationPlan $plan, string $json): MigratedObject
    {
        return $plan->apply(ObjectContentParser::parse($plan->former->fields, $json));
    }

    /**
     * @param array<string, Described> $fields
     * @param array<string, mixed> $members
     *
     * @return Described
     */
    protected static function place(array $fields, array $members = []): array
    {
        return $members + ['kind' => 'structure', 'fields' => $fields];
    }

    /**
     * @param array<string, Described> $fields
     *
     * @return Described
     */
    protected static function rows(array $fields): array
    {
        return ['kind' => 'list', 'of' => self::place($fields)];
    }

    /** @return array<string, string> the message of each finding by its pointer and its code */
    protected static function findings(ErrorReport $report): array
    {
        $findings = [];

        foreach ($report as $one) {
            $at = $one->pointer->toString() . ' ' . $one->code;
            $findings[$at] = (isset($findings[$at]) ? $findings[$at] . "\n" : '') . $one->message;
        }

        return $findings;
    }

    /**
     * @param array<string, Described> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function fields(array $fields): array
    {
        $described = [];

        foreach ($fields as $name => $field) {
            $field = self::withFields($field);

            if (\is_array($field['of'] ?? null)) {
                /** @var Described $of */
                $of = $field['of'];
                $field['of'] = self::withFields($of);
            }

            $described[] = ['name' => $name, 'classification' => 'public', 'description' => 'A field.'] + $field;
        }

        return $described;
    }

    /**
     * @param Described $field
     *
     * @return Described
     */
    private static function withFields(array $field): array
    {
        if (\is_array($field['fields'] ?? null)) {
            /** @var array<string, Described> $inner */
            $inner = $field['fields'];
            $field['fields'] = self::fields($inner);
        }

        return $field;
    }
}
