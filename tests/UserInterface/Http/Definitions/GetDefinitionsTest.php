<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Definitions;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class GetDefinitionsTest extends ApiTestCase
{
    private const string TYPE = '{"name":"%s","description":"A.","fields":[{"kind":"text","name":"title","classification":"pii","description":"A title.","filterable":true,"max_length":20},{"kind":"integer","name":"rank","classification":"public","description":"Its place.","filterable":true}],"lookups":[{"equal":["title"],"sort":"rank"}]}';

    public function testItShowsWholeTypesWithoutAToken(): void
    {
        // GIVEN
        foreach (['note', 'unit'] as $name) {
            $this->send('POST', '/types', \sprintf(self::TYPE, $name));
        }

        $this->send('PUT', '/profiles/staff', $profile = '{"description":"Reads.","types":{"unit":{"classifications":{"public":"show"}}}}');
        self::assertSame('{"types":[],"profiles":[],"next":null}', $this->send('GET', '/definitions?cursor=profiles/staff')->getContent());

        // WHEN
        $first = $this->send('GET', '/definitions?limit=1');
        $second = $this->send('GET', '/definitions?cursor=types/note');

        // THEN
        self::assertSame(\sprintf('{"types":[{"name":"note","version":"1.0","definition":%s,"migrations":[],"is_migrating":false}],"profiles":[],"next":"types/note"}', \sprintf(self::TYPE, 'note')), $first->getContent());
        self::assertSame(\sprintf('{"types":[{"name":"unit","version":"1.0","definition":%s,"migrations":[],"is_migrating":false}],"profiles":[{"name":"staff","revision":1,"profile":%s}],"next":null}', \sprintf(self::TYPE, 'unit'), $profile), $second->getContent());
    }

    #[TestWith(['limit=0', 'limit'])]
    #[TestWith(['limit=101', 'limit'])]
    #[TestWith(['cursor=unit', 'cursor'])]
    #[TestWith(['cursor=types/a_v1_b', 'cursor'])]
    #[TestWith(['cursor=types/aaaaaaaaaaaaaaaaaaaaaaaaa', 'cursor'])]
    #[TestWith(['page=2', 'page'])]
    public function testAParameterThatIsNoneIsNamed(string $query, string $parameter): void
    {
        // WHEN
        $response = $this->send('GET', '/definitions?' . $query);

        // THEN
        self::assertSame(400, $response->getStatusCode());
        self::assertSame([$parameter], array_column((array) self::json($response)['errors'], 'parameter'));
    }

    #[TestWith(['cursor=types/aaaaaaaaaaaaaaaaaaaaaaaa'])]
    #[TestWith(['cursor=profiles/a_v1_b'])]
    #[TestWith(['limit=100'])]
    public function testTheLongestNameIsOne(string $query): void
    {
        self::assertSame(200, $this->send('GET', '/definitions?' . $query)->getStatusCode());
    }
}
