<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Reader;
use App\Application\Objects\GetObject;
use App\Domain\Objects\ObjectId;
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
final readonly class GetObjectAction
{
    public function __construct(private GetObject $getObject) {}

    #[Route('/objects/{type}/{id}', name: 'get_object', requirements: ['type' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(summary: 'One object, with every field of its type or with what "select" names.', description: ListObjectsAction::SELECT, security: ReaderResolver::SECURITY)]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'The object.', content: new OA\JsonContent(ref: '#/components/schemas/Object'))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 410, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(
        Reader $reader,
        TypeName $type,
        ObjectId $id,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        SelectQuery $query = new SelectQuery(),
    ): JsonResponse {
        return ObjectJson::response(ObjectJson::of(($this->getObject)($reader, $type, $id, $query->select)));
    }
}
