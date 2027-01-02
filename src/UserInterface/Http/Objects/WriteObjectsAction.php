<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\WriteObjects;
use App\Application\Objects\WrittenObject;
use App\Domain\Objects\CallerIdentity;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class WriteObjectsAction
{
    public function __construct(private WriteObjects $writeObjects) {}

    #[Route('/writes', name: 'write_objects', defaults: Door::MANAGEMENT_ONLY, methods: ['POST'])]
    #[OA\Post(
        summary: 'Puts and deletes several objects, all of them or none.',
        description: 'The objects can be of several types, and each is named once. References are checked against the state after all the writes. The same request can be sent again, and changes nothing. At most 1000 objects change, those a deletion takes along or clears included.',
    )]
    #[OA\Parameter(
        name: WriteRequestReader::CALLER,
        in: 'header',
        required: true,
        description: 'Who writes. It is kept with each object. ' . WriteRequestReader::OF_THE_APPLICATION,
        schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1),
    )]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/Writes'))]
    #[OA\Response(response: 200, description: 'Everything is written.', content: new OA\JsonContent(ref: '#/components/schemas/WrittenObjects'))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(WriteObjectsRequest $request): Response
    {
        return new JsonResponse(['writes' => array_map(
            static fn(WrittenObject $one): array => ['type' => $one->key->type->value, 'id' => $one->key->id->value, 'revision' => $one->revision->value],
            iterator_to_array(($this->writeObjects)($request->writes, $request->caller), false),
        )]);
    }
}
