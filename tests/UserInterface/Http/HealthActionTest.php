<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HealthActionTest extends WebTestCase
{
    public function testItAnswersThatTheProcessIsUp(): void
    {
        // GIVEN
        $client = self::createClient();

        // WHEN
        $client->request('GET', '/health');

        // THEN
        self::assertResponseStatusCodeSame(200);
        self::assertSame('{"status":"ok"}', $client->getResponse()->getContent());
    }
}
