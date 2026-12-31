<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Access;

use App\Tests\UserInterface\Http\ApiTestCase;

/** A contract belongs to a unit. */
abstract class AccessApiTestCase extends ApiTestCase
{
    protected const string UNIT = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    protected const string PROFILE = '{"description":"Looks after the contracts of one unit.","types":{"contract":{"filter":"unit == given.unit","classifications":{"internal":"show"},"fields":{"title":"mask"}},"unit":{}},"parameters":["unit"]}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', '{"name": "unit", "description": "A unit.", "fields": [{"name": "name", "kind": "text", "classification": "public", "description": "Its name."}]}');
        $this->send('POST', '/types', '{"name": "contract", "description": "A contract.", "fields": [{"name": "unit", "kind": "reference", "to": "unit", "classification": "public", "description": "Whose it is."}, {"name": "title", "kind": "text", "classification": "internal", "description": "Its title."}, {"name": "scan", "kind": "file", "classification": "internal", "description": "A scan."}]}');
    }
}
