<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Types\ChangeLookups;
use App\Application\Types\SentLookups;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\CallerResolver;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\WriteRequestReader;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ChangeLookupsAction
{
    public function __construct(private ChangeLookups $changeLookups) {}

    #[Route('/types/{name}/lookups', name: 'change_lookups', requirements: ['name' => TypeName::PATTERN], methods: ['PUT'], defaults: Door::MANAGEMENT_ONLY)]
    #[OA\Put(
        summary: 'Gives a type the lookups it has from now on.',
        description: 'All of them: one that is not sent goes. It answers when they can be used, which takes longer the more objects there are. The same can be sent again, and finishes what was interrupted.',
    )]
    #[OA\Parameter(name: WriteRequestReader::EXPECTED_VERSION, in: 'header', description: 'The version the type has to be at. Lookups alone do not change it.', schema: new OA\Schema(type: 'string', example: '2.1'))]
    #[OA\Parameter(name: WriteRequestReader::CALLER, in: 'header', description: CallerResolver::MEANING, schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['lookups'],
        properties: [new OA\Property(property: 'lookups', ref: '#/components/schemas/Lookups')],
        type: 'object',
        additionalProperties: false,
    ))]
    #[OA\Response(response: 204, description: 'The type has these lookups, and no others.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $name, SentLookups $lookups, ?ExpectedVersion $expected, ?CallerIdentity $caller): Response
    {
        ($this->changeLookups)($name, $lookups, $expected, $caller);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
