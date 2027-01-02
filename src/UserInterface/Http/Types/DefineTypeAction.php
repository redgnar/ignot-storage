<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Access\FindOpeningProfiles;
use App\Application\Types\DefineType;
use App\Domain\Types\TypeDefinition;
use App\UserInterface\Http\Access\AffectedProfilesJson;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsController]
final readonly class DefineTypeAction
{
    public function __construct(private DefineType $defineType, private FindOpeningProfiles $openingProfiles, private UrlGeneratorInterface $urls) {}

    #[Route('/types', name: 'define_type', defaults: Door::MANAGEMENT_ONLY, methods: ['POST'])]
    #[OA\Post(summary: 'Defines a type.', description: 'The same definition can be sent again, and gets the same answer. "profiles" are the access profiles that see something of the type, and is missing when none does.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/TypeDefinition'))]
    #[OA\Response(
        response: 201,
        description: 'Objects of the type can be written.',
        headers: [new OA\Header(header: 'Location', description: 'Where to read the type.', schema: new OA\Schema(type: 'string'))],
        content: new OA\JsonContent(required: ['name'], properties: [new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'profiles', ref: '#/components/schemas/AffectedProfiles')]),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(TypeDefinition $definition): JsonResponse
    {
        ($this->defineType)($definition);
        $profiles = ($this->openingProfiles)($definition->name);

        return new JsonResponse(
            ['name' => $definition->name->value] + (\count($profiles) > 0 ? ['profiles' => AffectedProfilesJson::of($profiles)] : []),
            Response::HTTP_CREATED,
            ['Location' => $this->urls->generate('get_type', ['name' => $definition->name->value])],
        );
    }
}
