<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Application\Access\Reader;
use App\Application\Migrations\ListFailedObjects;
use App\Application\PageSize;
use App\Domain\Migrations\MigrationId;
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
final readonly class ListFailedObjectsAction
{
    public function __construct(private ListFailedObjects $listFailedObjects) {}

    #[Route('/types/{name}/migrations/{id}/failed_objects', name: 'list_failed_objects', requirements: ['name' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['GET'])]
    #[OA\Get(
        summary: 'The objects that do not pass a migration, by their ids.',
        description: 'They are kept until the next migration of the type begins. The "next" of a page is the "cursor" of the one after it. The token has to show everything of the type.',
        security: ReaderResolver::SECURITY,
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'One page of them.', content: new OA\JsonContent(
        required: ['failed_objects', 'next'],
        properties: [
            new OA\Property(property: 'failed_objects', type: 'array', items: new OA\Items(ref: '#/components/schemas/FailedObject')),
            new OA\Property(property: 'next', description: 'Null on the last page.', type: ['string', 'null']),
        ],
    ))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    public function __invoke(
        Reader $reader,
        TypeName $name,
        MigrationId $id,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ListFailedObjectsQuery $query = new ListFailedObjectsQuery(),
    ): JsonResponse {
        $page = ($this->listFailedObjects)($reader, $name, $id, new PageSize($query->limit), $query->cursor === null ? null : new ObjectId($query->cursor));

        return new JsonResponse(['failed_objects' => MigrationJson::failedObjects($page->objects), 'next' => $page->next?->value]);
    }
}
