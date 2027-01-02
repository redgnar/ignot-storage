<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Definitions;

use App\Application\Definitions\PlanDefinitions;
use App\Application\Definitions\SentFiles;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class PlanDefinitionsAction
{
    public function __construct(private PlanDefinitions $planDefinitions, private PlanJson $json) {}

    #[Route('/definitions/plan', name: 'plan_definitions', defaults: Door::MANAGEMENT_ONLY, methods: ['POST'])]
    #[OA\Post(
        summary: 'Says what would have to be done for the store to have these types and profiles. It changes nothing.',
        description: 'The steps are in an order in which each request is accepted. What the store has and the document does not is named, and stays. With findings there are no steps. Values that objects share are not looked for.',
    )]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/Definitions'))]
    #[OA\Response(response: 200, description: 'The plan, also when something is in the way.', content: new OA\JsonContent(ref: '#/components/schemas/DefinitionsPlan'))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    public function __invoke(SentFiles $files): JsonResponse
    {
        return JsonResponse::fromJsonString($this->json->write(($this->planDefinitions)($files)));
    }
}
