<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Types\GetType;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GetTypeAction
{
    public function __construct(private GetType $getType, private TypeDefinitionParser $definitions) {}

    #[Route('/types/{name}', name: 'get_type', requirements: ['name' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(summary: 'One type, as it was defined. Members that have their default value are left out.')]
    #[OA\Response(
        response: 200,
        description: 'The type.',
        content: new OA\JsonContent(
            required: ['version', 'definition'],
            properties: [
                new OA\Property(property: 'version', type: 'string', example: '1.0'),
                new OA\Property(property: 'definition', ref: '#/components/schemas/TypeDefinition'),
            ],
        ),
    )]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $name): JsonResponse
    {
        $type = ($this->getType)($name);

        return JsonResponse::fromJsonString(\sprintf(
            '{"version":"%s","definition":%s}',
            $type->version->toString(),
            $this->definitions->write($type->definition),
        ));
    }
}
