<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\PageSize;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeState;
use App\Domain\Types\TypeVersion;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use App\Tests\Domain\Types\DefinitionTestCase;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;

/** The SQL of every filter that can be written, with the bound values put back in their places. */
final class FilterSqlTest extends DefinitionTestCase
{
    /** Two values of each kind, as they are written in a filter and as they are bound. */
    private const array KINDS = [
        'text' => [['max_length' => 9], "'a'", "'b'", "'a'", "'b'"],
        'integer' => [[], '1', '-2', '1', '-2'],
        'decimal' => [['precision' => 5, 'scale' => 2], '1.5', '-2', "'1.50'", "'-2.00'"],
        'date' => [[], "'2026-12-30'", "'2026-12-31'", "'2026-12-30'", "'2026-12-31'"],
        'datetime' => [[], "'2026-12-31T01:00:00+02:00'", "'2026-12-31T00:00:00Z'", "'2026-12-30 23:00:00'", "'2026-12-31 00:00:00'"],
        'boolean' => [[], 'true', 'false', 'true', 'false'],
        'choice' => [['options' => ['a', 'b']], "'a'", "'b'", "'a'", "'b'"],
    ];

    /** The condition, its SQL and the SQL of its opposite: for a mandatory field, then for one that may have no value. */
    private const array CONDITIONS = [
        ['F == A', 'F = A', 'F <> A', 'F = A', '(F <> A OR F IS NULL)'],
        ['F != A', 'F <> A', 'F = A', '(F <> A OR F IS NULL)', 'F = A'],
        ['F < A', 'F < A', 'F >= A', 'F < A', '(F >= A OR F IS NULL)'],
        ['F <= A', 'F <= A', 'F > A', 'F <= A', '(F > A OR F IS NULL)'],
        ['F > A', 'F > A', 'F <= A', 'F > A', '(F <= A OR F IS NULL)'],
        ['F >= A', 'F >= A', 'F < A', 'F >= A', '(F < A OR F IS NULL)'],
        ['F in [A]', '(F = A)', '(F <> A)', '(F = A)', '((F <> A) OR F IS NULL)'],
        ['F in [A, B]', '(F = A OR F = B)', '(F <> A AND F <> B)', '(F = A OR F = B)', '((F <> A AND F <> B) OR F IS NULL)'],
        ['F not in [A]', '(F <> A)', '(F = A)', '((F <> A) OR F IS NULL)', '(F = A)'],
        ['F not in [A, B]', '(F <> A AND F <> B)', '(F = A OR F = B)', '((F <> A AND F <> B) OR F IS NULL)', '(F = A OR F = B)'],
        ['F == null', 'F IS NULL', 'F IS NOT NULL', 'F IS NULL', 'F IS NOT NULL'],
        ['F != null', 'F IS NOT NULL', 'F IS NULL', 'F IS NOT NULL', 'F IS NULL'],
    ];

    #[DataProvider('conditions')]
    public function testAConditionBecomesSql(string $kind, bool $required, string $filter, string $sql): void
    {
        self::assertSame($sql, self::sql($filter, [['name' => 'f', 'kind' => $kind, 'required' => $required] + self::KINDS[$kind][0]]));
    }

    /** @return iterable<string, array{string, bool, string, string}> */
    public static function conditions(): iterable
    {
        foreach (self::KINDS as $kind => [, $a, $b, $boundA, $boundB]) {
            $write = static fn(string $condition): string => strtr($condition, ['F' => 'f', 'A' => $a, 'B' => $b]);
            // The words of SQL have the same letters as the places of the values.
            $bound = static fn(string $sql): string => (string) preg_replace(['/\bF\b/', '/\bA\b/', '/\bB\b/'], ['d."f"', $boundA, $boundB], $sql);

            foreach (self::CONDITIONS as [$condition, $mandatory, $mandatoryOpposite, $optional, $optionalOpposite]) {
                $filter = $write($condition);
                yield "$kind, mandatory: $filter" => [$kind, true, $filter, $bound($mandatory)];
                yield "$kind, mandatory: not ($filter)" => [$kind, true, "not ($filter)", $bound($mandatoryOpposite)];
                yield "$kind: $filter" => [$kind, false, $filter, $bound($optional)];
                yield "$kind: not ($filter)" => [$kind, false, "not ($filter)", $bound($optionalOpposite)];
            }
        }
    }

    #[DataProvider('answers')]
    public function testABooleanFieldAnswersByItself(bool $required, string $filter, string $sql): void
    {
        self::assertSame($sql, self::sql($filter, [['name' => 'f', 'kind' => 'boolean', 'required' => $required]]));
    }

    /** @return iterable<array{bool, string, string}> */
    public static function answers(): iterable
    {
        foreach (['not f', '!f', 'not (f)', 'not not not f'] as $opposite) {
            yield [true, $opposite, 'd."f" <> true'];
            yield [false, $opposite, '(d."f" <> true OR d."f" IS NULL)'];
        }

        foreach (['f', '(f)', 'not not f', '!(!f)'] as $answer) {
            yield [true, $answer, 'd."f" = true'];
            yield [false, $answer, 'd."f" = true'];
        }
    }

    public function testAPartOfATextIsLookedForInTheFoldedColumn(): void
    {
        $field = ['name' => 'f', 'kind' => 'text', 'max_length' => 9, 'searchable' => true];

        self::assertSame("d.\"_folded_f\" LIKE '%a!!!_!%\\%' ESCAPE '!'", self::sql("f contains 'Ą!_%\\\\'", [$field]));
        self::assertSame("(d.\"_folded_f\" LIKE '%a%' ESCAPE '!') IS NOT TRUE", self::sql("not (f contains 'a')", [$field]));
    }

    public function testAStructureIsSearchedByItself(): void
    {
        $fields = [['name' => 's', 'kind' => 'structure', 'fields' => [self::field(['name' => 'f', 'max_length' => 9, 'searchable' => true])]]];

        self::assertSame("d.id IN (SELECT s_s.parent_id FROM data_customer_v1_s s_s WHERE s_s.\"_folded_f\" LIKE '%a%' ESCAPE '!')", self::sql("s.f contains 'a'", $fields));
        self::assertSame("(s_s.\"_folded_f\" LIKE '%a%' ESCAPE '!') IS NOT TRUE", self::sql("not (s.f contains 'a')", $fields));
    }

    #[DataProvider('joined')]
    public function testJoinedConditionsBecomeSql(string $filter, string $sql): void
    {
        $fields = array_map(static fn(string $name): array => ['name' => $name, 'kind' => 'integer', 'required' => true], ['a', 'b', 'c']);

        self::assertSame(
            strtr($sql, ['a' => 'd."a"', 'b' => 'd."b"', 'c' => 'd."c"']),
            self::sql(strtr($filter, ['A' => 'a == 1', 'B' => 'b < 2', 'C' => 'c != 3']), $fields),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function joined(): iterable
    {
        foreach ([
            // Two conditions, with every place a "not" can take.
            'A and B' => '(a = 1 AND b < 2)',
            'not (A) and B' => '(a <> 1 AND b < 2)',
            'A and not (B)' => '(a = 1 AND b >= 2)',
            'not (A) and not (B)' => '(a <> 1 AND b >= 2)',
            'not (A and B)' => '(a <> 1 OR b >= 2)',
            'not (not (A) and B)' => '(a = 1 OR b >= 2)',
            'not (A and not (B))' => '(a <> 1 OR b < 2)',
            'not (not (A) and not (B))' => '(a = 1 OR b < 2)',
            'A or B' => '(a = 1 OR b < 2)',
            'not (A) or B' => '(a <> 1 OR b < 2)',
            'A or not (B)' => '(a = 1 OR b >= 2)',
            'not (A) or not (B)' => '(a <> 1 OR b >= 2)',
            'not (A or B)' => '(a <> 1 AND b >= 2)',
            'not (not (A) or B)' => '(a = 1 AND b >= 2)',
            'not (A or not (B))' => '(a <> 1 AND b < 2)',
            'not (not (A) or not (B))' => '(a = 1 AND b < 2)',

            // Three conditions, without parentheses and with them in either place.
            'A and B and C' => '((a = 1 AND b < 2) AND c <> 3)',
            '(A and B) and C' => '((a = 1 AND b < 2) AND c <> 3)',
            'A and (B and C)' => '(a = 1 AND (b < 2 AND c <> 3))',
            'A and B or C' => '((a = 1 AND b < 2) OR c <> 3)',
            '(A and B) or C' => '((a = 1 AND b < 2) OR c <> 3)',
            'A and (B or C)' => '(a = 1 AND (b < 2 OR c <> 3))',
            'A or B and C' => '(a = 1 OR (b < 2 AND c <> 3))',
            '(A or B) and C' => '((a = 1 OR b < 2) AND c <> 3)',
            'A or (B and C)' => '(a = 1 OR (b < 2 AND c <> 3))',
            'A or B or C' => '((a = 1 OR b < 2) OR c <> 3)',
            '(A or B) or C' => '((a = 1 OR b < 2) OR c <> 3)',
            'A or (B or C)' => '(a = 1 OR (b < 2 OR c <> 3))',
            'not (A and B or C)' => '((a <> 1 OR b >= 2) AND c = 3)',
            'not (A and (B or C))' => '(a <> 1 OR (b >= 2 AND c = 3))',
            'A and not (B or C)' => '(a = 1 AND (b >= 2 AND c = 3))',

            // The other spellings.
            'A && B || !(C)' => '((a = 1 AND b < 2) OR c = 3)',
            '((A))' => 'a = 1',
        ] as $filter => $sql) {
            yield $filter => [$filter, $sql];
        }
    }

    #[DataProvider('onLists')]
    public function testAConditionOnAListAsksForAnEntry(string $filter, string $sql, bool $ofTexts = false): void
    {
        $entry = $ofTexts ? ['kind' => 'text', 'max_length' => 9, 'searchable' => true] : ['kind' => 'integer', 'filterable' => true];
        self::assertSame($sql, self::sql($filter, [['name' => 'l', 'kind' => 'list', 'of' => $entry]]));
    }

    /** @return iterable<array{0: string, 1: string, 2?: bool}> */
    public static function onLists(): iterable
    {
        yield ['l < 1', 'd.id IN (SELECT e.parent_id FROM data_customer_v1_l e WHERE e."value" < 1)'];
        yield ['l != 1', '(SELECT 1 FROM data_customer_v1_l e WHERE e.parent_id = d.id AND e."value" = 1 LIMIT 1) IS NULL'];
        yield ['l in [1, 2]', 'd.id IN (SELECT e.parent_id FROM data_customer_v1_l e WHERE (e."value" = 1 OR e."value" = 2))'];
        yield ['l contains "A!_%"', "d.id IN (SELECT e.parent_id FROM data_customer_v1_l e WHERE e.\"_folded_value\" LIKE '%a!!!_!%%' ESCAPE '!')", true];
        yield ['l == null', '(SELECT 1 FROM data_customer_v1_l e WHERE e.parent_id = d.id AND e."value" IS NOT NULL LIMIT 1) IS NULL'];
    }

    /** @param list<array<string, mixed>> $fields */
    private static function sql(string $filter, array $fields): string
    {
        $definition = self::parse(array_map(static fn(array $field): \stdClass => self::field($field + ($field['kind'] === 'list' || $field['kind'] === 'structure' ? [] : ['filterable' => true])), $fields));
        $type = new Type(new TypeId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), $definition, new TypeVersion(new MajorVersion(1), new MinorVersion(0)), TypeState::Active, new \DateTimeImmutable(), new \DateTimeImmutable());
        $query = ObjectQuery::page(VisibleType::everything($type), $definition->fields, FilterParser::parse($filter, $definition->fields), new ObjectSort(), new PageSize(1), null);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (new ObjectQueryCompiler($connection)->compile($query) as $part) {
            self::assertSame(1, preg_match('/ [a-z_]+\.?id(?: = d\.id)? WHERE (.+) ORDER BY /', $part->getSQL(), $where));
            $values = [];

            foreach ($part->getParameters() as $name => $value) {
                $values[':' . $name] = \is_string($value) ? "'$value'" : (string) json_encode($value);
            }

            return strtr($where[1], $values);
        }

        self::fail('There is no SQL.');
    }
}
