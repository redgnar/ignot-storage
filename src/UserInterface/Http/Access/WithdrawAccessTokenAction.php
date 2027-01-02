<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\WithdrawAccessToken;
use App\Domain\Access\AccessTokenText;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class WithdrawAccessTokenAction
{
    public function __construct(private WithdrawAccessToken $withdrawAccessToken) {}

    #[Route('/access-tokens', name: 'withdraw_access_token', defaults: Door::MANAGEMENT_ONLY, methods: ['DELETE'])]
    #[OA\Delete(
        summary: 'Ends an access token before its time.',
        description: 'The token to end is in the header "Authorization", as "Bearer", a space and the token, and never in the address. It can be sent again, and also for a token that has ended or never existed. One that an issuer has signed is refused, because the store cannot end it.',
        security: [['token' => []], ['token' => [], 'application' => []]],
    )]
    #[OA\Response(response: 204, description: 'The token opens nothing any more.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(AccessTokenText $token): Response
    {
        ($this->withdrawAccessToken)($token);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
