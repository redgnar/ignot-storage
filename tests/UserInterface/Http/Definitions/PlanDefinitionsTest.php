<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Definitions;

use App\Tests\UserInterface\Http\ApiTestCase;
use App\UserInterface\Http\Definitions\SentFilesResolver;
use PHPUnit\Framework\Attributes\TestWith;

final class PlanDefinitionsTest extends ApiTestCase
{
    private const string FIELD = '{"kind":"integer","name":"%s","classification":"public","description":"A.","filterable":true}';

    private const string TYPE = '{"name":"unit","description":"A.","fields":[%s]%s}';

    public function testAPlanSaysEverythingAndChangesNothing(): void
    {
        // GIVEN
        $this->send('POST', '/types', \sprintf(self::TYPE, \sprintf(self::FIELD . ',' . self::FIELD, 'size', 'rank'), ',"lookups":[{"equal":["size"],"sort":"rank"}]'));
        $this->send('POST', '/types', '{"name":"payroll","description":"A.","fields":[' . \sprintf(self::FIELD, 'size') . ']}');
        $this->send('PUT', '/profiles/staff', '{"description":"Reads.","types":{"unit":{"classifications":{"public":"show"}}}}');
        $before = $this->send('GET', '/definitions')->getContent();
        $fields = \sprintf(self::FIELD . ',' . self::FIELD . ',' . self::FIELD, 'size', 'rank', 'year');

        // WHEN
        $response = $this->send('POST', '/definitions/plan', '{"types":{"unit":' . \sprintf(self::TYPE, $fields, '') . '},"profiles":{"auditor":{"description":"Reads.","types":{"unit":{}}}}}');

        // THEN
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            '{"steps":[{"do":"change","type":"unit","version":"1.0","differences":["the field \"year\" is new"],"profiles":["staff"],"definition":' . \sprintf(self::TYPE, $fields, ',"lookups":[{"equal":["size"],"sort":"rank"}]')
            . '},{"do":"save","profile":"auditor","revision":0}],"lookups":{"kept":["unit"],"lost":[]},"only_in_the_store":{"types":["payroll"],"profiles":["staff"]},"findings":[]}',
            $response->getContent(),
        );
        self::assertSame($before, $this->send('GET', '/definitions')->getContent());
    }

    public function testAPlanHasTheWholeMigrationOnlyWhenTheFileIsNotEnough(): void
    {
        // GIVEN
        $this->send('POST', '/types', \sprintf(self::TYPE, \sprintf(self::FIELD . ',' . self::FIELD, 'size', 'rank'), ''));
        $this->send('POST', '/types', str_replace('"unit"', '"work"', \sprintf(self::TYPE, \sprintf(self::FIELD . ',' . self::FIELD, 'size', 'rank'), ',"lookups":[{"equal":["rank"],"sort":"size"}]')));
        $after = \sprintf(self::TYPE, \sprintf(self::FIELD . ',' . self::FIELD, 'width', 'rank'), '');
        $migration = '{"definition":' . $after . ',"steps":[{"rename":{"from":"size","to":"width"}}]}';
        $works = str_replace('"unit"', '"work"', '{"types":{"work":' . $after . '},"migrations":{"work":{"1":' . $migration . '}}}');

        // WHEN
        $plan = self::json($this->send('POST', '/definitions/plan', '{"types":{"unit":' . $after . '},"migrations":{"unit":{"01-width":' . $migration . '}}}'));
        $kept = self::json($this->send('POST', '/definitions/plan', $works));

        // THEN
        $step = ['do' => 'migrate', 'type' => 'unit', 'version' => '1.0', 'with' => '01-width', 'differences' => ['the field "size" becomes "width"'], 'profiles' => [], 'can_be_tried' => true];
        self::assertSame([$step], $plan['steps']);
        $migrations = array_column((array) $kept['steps'], 'migration');
        self::assertSame([[['rename' => ['from' => 'size', 'to' => 'width']]]], array_column($migrations, 'steps'));
        self::assertSame([[['equal' => ['rank'], 'sort' => 'width']]], array_column(array_column($migrations, 'definition'), 'lookups'));
    }

    public function testAFindingNamesItsFile(): void
    {
        // WHEN
        $response = $this->send('POST', '/definitions/plan', '{"types":{"unit":' . \sprintf(self::TYPE, '', '') . '}}');

        // THEN
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([[], [['file' => 'types/unit.json', 'pointer' => '/fields', 'code' => 'schema.minItems']]], [self::json($response)['steps'], array_map(static fn(mixed $one): array => array_diff_key((array) $one, ['message' => true]), (array) self::json($response)['findings'])]);
    }

    public function testANumberNobodyCanKeepIsAFindingAtItsFile(): void
    {
        // WHEN
        $plan = self::json($this->send('POST', '/definitions/plan', \sprintf('{"types":{"unit":{"fields":[{},{"min":1e400}]},"work":%s},"profiles":{"staff":{"types":{"ghost":{"sum":-1e400}}}}}', \sprintf(self::TYPE, '', ''))));

        // THEN
        self::assertSame([
            ['types/unit.json', '/fields/1/min', 'definition.number_too_large'],
            ['types/work.json', '/fields', 'schema.minItems'],
            ['profiles/staff.json', '/types/ghost/sum', 'definition.number_too_large'],
        ], array_map(static fn(mixed $one): array => array_values(array_diff_key((array) $one, ['message' => true])), (array) $plan['findings']));
    }

    /** @param list<array<string, string>> $errors */
    #[TestWith(['{"types":', 400, [['pointer' => '', 'code' => 'source.malformed_json']]])]
    #[TestWith(['[]', 422, [['pointer' => '', 'code' => 'schema.type']]])]
    #[TestWith(['{"types":[],"profiles":{}}', 422, [['pointer' => '/types', 'code' => 'schema.type']]])]
    #[TestWith(['{"objects":{}}', 422, [['pointer' => '/objects', 'code' => 'schema.additionalProperties']]])]
    #[TestWith(['{"migrations":{"unit":[]}}', 422, [['pointer' => '/migrations/unit', 'code' => 'schema.type']]])]
    #[TestWith(['{"types":{"unit":{},"unit":{}}}', 422, [['pointer' => '/types/unit', 'code' => 'source.repeated_key']]])]
    public function testWhatIsNoDirectoryIsRefused(string $body, int $status, array $errors): void
    {
        self::assertProblem($status, $errors, $this->send('POST', '/definitions/plan', $body));
    }

    public function testItHasALimit(): void
    {
        // GIVEN
        $body = '{"types":{}}';

        // THEN
        self::assertSame(200, $this->send('POST', '/definitions/plan', str_pad($body, SentFilesResolver::MAX_BYTES))->getStatusCode());
        self::assertSame(413, $this->send('POST', '/definitions/plan', str_pad($body, SentFilesResolver::MAX_BYTES + 1))->getStatusCode());
    }
}
