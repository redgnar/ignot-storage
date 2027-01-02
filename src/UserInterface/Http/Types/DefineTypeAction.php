<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Types\DefineType;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\TypeDefinition;
use App\UserInterface\Http\CallerResolver;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\WriteRequestReader;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsController]
final readonly class DefineTypeAction
{
    public function __construct(private DefineType $defineType, private UrlGeneratorInterface $urls) {}

    #[Route('/types', name: 'define_type', defaults: Door::MANAGEMENT_ONLY, methods: ['POST'])]
    #[OA\Post(summary: 'Defines a type.', description: 'The same definition can be sent again, and gets the same answer.')]
    #[OA\Parameter(name: WriteRequestReader::CALLER, in: 'header', description: CallerResolver::MEANING, schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/TypeDefinition'))]
    #[OA\Response(
        response: 201,
        description: 'Objects of the type can be written.',
        headers: [new OA\Header(header: 'Location', description: 'Where to read the type.', schema: new OA\Schema(type: 'string'))],
        content: new OA\JsonContent(required: ['name'], properties: [new OA\Property(property: 'name', type: 'string')]),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(TypeDefinition $definition, ?CallerIdentity $caller): JsonResponse
    {
        ($this->defineType)($definition, $caller);

        return new JsonResponse(
            ['name' => $definition->name->value],
            Response::HTTP_CREATED,
            ['Location' => $this->urls->generate('get_type', ['name' => $definition->name->value])],
        );
    }
}
