<?php

declare(strict_types=1);

namespace App\Tests\Application\Metrics;

use App\Application\Metrics\MeasuredRequest;
use App\Application\Metrics\MeasuredWrite;
use App\Application\Metrics\RequestMeasures;
use App\Application\Metrics\RouteName;
use App\Domain\Types\TypeName;
use PHPUnit\Framework\TestCase;

final class RequestMeasuresTest extends TestCase
{
    public function testItAddsUpWhatARequestCost(): void
    {
        // GIVEN
        $measures = new RequestMeasures();
        $measures->begin();
        $measures->sees(new TypeName('unit'));
        $measures->sees(new TypeName('contract'));

        // WHEN
        $measures->query(2_000_000_000, false);
        $measures->query(1_000_000_000, true);
        $measures->fetch(500_000_000);
        $measures->objects(2);
        $measures->objects(1);
        $measures->write(2, false);
        $measures->write(0, true);
        $measured = $measures->finish(RouteName::of('write_object'), new TypeName('contract'), 503);

        // THEN
        self::assertSame(['write_object', 'contract', 503, 2, 3.5, 3], [$measured->route->value, $measured->type?->value, $measured->status, $measured->queries, $measured->secondsInDatabase, $measured->objects]);
        self::assertEquals(new MeasuredWrite(1.0, 2, 1), $measured->write);
        self::assertGreaterThan(0, $measured->seconds);
        self::assertLessThan(5, $measured->seconds);
    }

    public function testATypeNobodySawOrMayKnowOfIsLeftOut(): void
    {
        // GIVEN
        $type = new TypeName('contract');
        $unseen = new RequestMeasures();
        $unseen->begin();
        $unseen->sees(new TypeName('unit'));
        $refused = new RequestMeasures();
        $refused->begin();
        $refused->sees($type);
        $refused->refuse();

        // THEN
        self::assertNull($unseen->finish(RouteName::none(), $type, 404)->type);
        self::assertNull($refused->finish(RouteName::none(), $type, 403)->type);
    }

    public function testNothingOfARequestIsLeftForTheNext(): void
    {
        // GIVEN
        $type = new TypeName('contract');
        $measures = new RequestMeasures();
        $measures->begin();
        $measures->sees($type);
        $measures->refuse();
        $measures->query(1, true);
        $measures->objects(1);
        $measures->write(1, true);

        // WHEN
        $measures->begin();
        $next = $measures->finish(RouteName::none(), $type, 200);

        // THEN
        self::assertEquals(new MeasuredRequest(RouteName::none(), null, 200, $next->seconds, 0, 0.0, null, null), $next);

        // WHEN
        $measures->sees($type);

        // THEN
        self::assertSame('contract', $measures->finish(RouteName::none(), $type, 200)->type?->value);
    }
}
