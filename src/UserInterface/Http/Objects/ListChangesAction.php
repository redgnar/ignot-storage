<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Reader;
use App\Application\Objects\ChangeOperation;
use App\Application\Objects\ChangePage;
use App\Application\Objects\ChangePosition;
use App\Application\Objects\GetLatestChange;
use App\Application\Objects\ListChanges;
use App\Application\Objects\ObjectChange;
use App\Application\PageSize;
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
final readonly class ListChangesAction
{
    public function __construct(private ListChanges $listChanges, private GetLatestChange $getLatestChange) {}

    #[Route('/changes/{type}', name: 'list_changes', requirements: ['type' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(
        summary: 'What changed in a type after a change its reader has already seen, oldest first.',
        description: 'The "last" of an answer is the "after" of the next request. After "latest" there are no changes: it tells where to start for whoever does not need the earlier ones. With "select" each object comes along, as a list would show it now. A 409 means: begin again. Its code says whether the type was migrated, the store was brought back from a copy, or the change has not happened.',
        security: ReaderResolver::SECURITY,
    )]
    #[OA\Response(
        response: 200,
        description: 'The next changes.',
        content: new OA\JsonContent(
            required: ['changes', 'last', 'more'],
            properties: [
                new OA\Property(property: 'changes', type: 'array', items: new OA\Items(
                    required: ['operation', 'id', 'revision', 'at'],
                    properties: [
                        new OA\Property(property: 'operation', type: 'string', enum: ChangeOperation::class),
                        new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'The object that changed.'),
                        new OA\Property(property: 'revision', type: 'integer', description: 'The one the change made.'),
                        new OA\Property(property: 'at', type: 'string', format: 'date-time'),
                        new OA\Property(
                            property: 'object',
                            description: 'With "select" only, and at the last change of each object here. Null when the object is gone.',
                            oneOf: [new OA\Schema(ref: '#/components/schemas/Object'), new OA\Schema(type: 'null')],
                        ),
                    ],
                )),
                new OA\Property(property: 'last', type: 'string', description: 'Everything up to here has been answered.', example: 'v2.220'),
                new OA\Property(property: 'more', type: 'boolean', description: 'Whether the next request has something to answer already.'),
            ],
        ),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(
        Reader $reader,
        TypeName $type,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ListChangesQuery $query = new ListChangesQuery(),
    ): JsonResponse {
        $page = $query->after === ListChangesQuery::LATEST
            ? ($this->getLatestChange)($reader, $type)
            : ($this->listChanges)($reader, $type, new PageSize($query->limit), $query->after === '0' ? null : ChangePosition::read($query->after), $query->select);

        return ObjectJson::response([
            'changes' => array_map(static fn(ObjectChange $change): array => [
                'operation' => $change->operation->value,
                'id' => $change->id->value,
                'revision' => $change->revision->value,
                'at' => ObjectJson::moment($change->at),
            ] + self::object($page, $change), iterator_to_array($page->changes, false)),
            'last' => $page->last?->toString() ?? '0',
            'more' => $page->more,
        ]);
    }

    /** @return array{object?: array<string, mixed>|null} */
    private static function object(ChangePage $page, ObjectChange $change): array
    {
        if ($page->objects === null || !$page->changes->isLastOfItsObject($change)) {
            return [];
        }

        $object = $page->objects->of($change->id);

        return ['object' => $object === null ? null : ObjectJson::of($object)];
    }
}
