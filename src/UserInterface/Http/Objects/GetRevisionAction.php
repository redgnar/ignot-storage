<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Reader;
use App\Application\Objects\GetRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Access\ReaderResolver;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GetRevisionAction
{
    public function __construct(private GetRevision $getRevision) {}

    #[Route('/objects/{type}/{id}/revisions/{revision}', name: 'get_revision', requirements: ['type' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(summary: 'One revision of an object, with every field of its type or those "select" names.', security: ReaderResolver::SECURITY)]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'revision', in: 'path', required: true, schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 1))]
    #[OA\Response(response: 200, description: 'The revision.', content: new OA\JsonContent(ref: '#/components/schemas/Revision'))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(
        Reader $reader,
        TypeName $type,
        ObjectId $id,
        RevisionNumber $revision,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        RevisionQuery $query = new RevisionQuery(),
    ): JsonResponse {
        return ObjectJson::response(ObjectJson::ofRevision(($this->getRevision)($reader, $type, $id, $revision, $query->select, $query->content)));
    }
}
