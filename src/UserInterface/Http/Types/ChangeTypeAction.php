<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Types\ChangeType;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Access\AffectedProfilesJson;
use App\UserInterface\Http\CallerResolver;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\WriteRequestReader;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ChangeTypeAction
{
    public function __construct(private ChangeType $changeType) {}

    #[Route('/types/{name}', name: 'change_type', requirements: ['name' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['PUT'])]
    #[OA\Put(
        summary: 'Gives a type another definition.',
        description: 'The whole definition is sent. It answers when objects can be written by it, which can take longer the more objects there are. When a difference needs a migration, nothing is changed, and the answer is 409 with a finding for each of those. It is 409 too when objects share a value that would be unique, with the first of them. The same can be sent again, and finishes what was interrupted.',
    )]
    #[OA\Parameter(name: WriteRequestReader::EXPECTED_VERSION, in: 'header', description: 'The version the type has to be at. Without it, the definition replaces whatever somebody else has just changed.', schema: new OA\Schema(type: 'string', example: '2.1'))]
    #[OA\Parameter(name: WriteRequestReader::CALLER, in: 'header', description: CallerResolver::MEANING, schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/TypeDefinition'))]
    #[OA\Response(response: 200, description: 'The type has this definition, and access profiles are affected by it.', content: new OA\JsonContent(required: ['profiles'], properties: [new OA\Property(property: 'profiles', ref: '#/components/schemas/AffectedProfiles')]))]
    #[OA\Response(response: 204, description: 'The type has this definition, and no access profile is affected by it.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $name, TypeDefinition $definition, ?ExpectedVersion $expected, ?CallerIdentity $caller): Response
    {
        $affected = ($this->changeType)($name, $definition, $expected, $caller);

        return \count($affected) > 0
            ? new JsonResponse(['profiles' => AffectedProfilesJson::of($affected)])
            : new Response(status: Response::HTTP_NO_CONTENT);
    }
}
