<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\IssueAccessToken;
use App\Application\Access\TrustedCaller;
use App\Domain\Access\Document\AccessTokenRequestDocument;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\ObjectJson;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class IssueAccessTokenAction
{
    public function __construct(private IssueAccessToken $issueAccessToken) {}

    #[Route('/access-tokens', name: 'issue_access_token', defaults: Door::MANAGEMENT_ONLY, methods: ['POST'])]
    #[OA\Post(summary: 'Issues an access token for a profile.', description: 'It stands for the profile, the values the profile leaves open and the person who reads. Whoever holds it can change none of them.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AccessTokenRequestDocument'))]
    #[OA\Response(
        response: 201,
        description: 'The token. It cannot be read again.',
        content: new OA\JsonContent(required: ['token', 'ends_at'], properties: [
            new OA\Property(property: 'token', type: 'string'),
            new OA\Property(property: 'ends_at', type: 'string', format: 'date-time'),
        ]),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(AccessTokenRequestDocument $request, TrustedCaller $caller): JsonResponse
    {
        $issued = ($this->issueAccessToken)($request, $caller);

        return new JsonResponse(
            ['token' => $issued->text->value, 'ends_at' => ObjectJson::moment($issued->endsAt)],
            Response::HTTP_CREATED,
            ['Cache-Control' => 'no-store'],
        );
    }
}
