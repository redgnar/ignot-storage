<?php

declare(strict_types=1);

namespace App\UserInterface\Http;

use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class HealthAction
{
    #[Route('/health', name: 'health', methods: ['GET'])]
    #[OA\Get(summary: 'The process answers requests. Says nothing about the database.')]
    #[OA\Response(
        response: 200,
        description: 'The process is up.',
        content: new OA\JsonContent(
            required: ['status'],
            properties: [new OA\Property(property: 'status', type: 'string', enum: ['ok'])],
        ),
    )]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['status' => 'ok']);
    }
}
