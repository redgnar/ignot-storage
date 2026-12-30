<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Tests\UserInterface\Http\ApiTestCase;

final class ListInterruptedTest extends ApiTestCase
{
    public function testAListThatTakesTooLongIsRefused(): void
    {
        // GIVEN
        self::getContainer()->set(ObjectReader::class, new class implements ObjectReader {
            public function read(ObjectQuery $query): ObjectViews
            {
                throw new ReadInterrupted(new \RuntimeException());
            }

            public function snapshot(\Closure $work): mixed
            {
                throw new ReadInterrupted(new \RuntimeException());
            }
        });
        $this->send('POST', '/types', '{"name": "order", "description": "An order.", "fields": [{"name": "paid", "kind": "boolean", "classification": "public", "description": "Paid."}]}');

        // THEN
        self::assertProblem(503, [], $this->send('GET', '/objects/order'));
    }
}
