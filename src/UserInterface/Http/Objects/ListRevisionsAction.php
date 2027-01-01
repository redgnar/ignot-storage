<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Reader;
use App\Application\Objects\ListRevisions;
use App\Application\Objects\RevisionSummary;
use App\Application\PageSize;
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
final readonly class ListRevisionsAction
{
    public function __construct(private ListRevisions $listRevisions) {}

    #[Route('/objects/{type}/{id}/revisions', name: 'list_revisions', requirements: ['type' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(
        summary: 'The revisions of an object, newest first and without their contents.',
        description: 'The "next" of a page is the "cursor" of the one after it.',
        security: ReaderResolver::SECURITY,
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(
        response: 200,
        description: 'One page of revisions.',
        content: new OA\JsonContent(
            required: ['revisions', 'next'],
            properties: [
                new OA\Property(property: 'revisions', type: 'array', items: new OA\Items(ref: '#/components/schemas/RevisionSummary')),
                new OA\Property(property: 'next', description: 'Null on the last page.', type: ['integer', 'null']),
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
        ObjectId $id,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ListRevisionsQuery $query = new ListRevisionsQuery(),
    ): JsonResponse {
        $page = ($this->listRevisions)($reader, $type, $id, new PageSize($query->limit), $query->cursor === null ? null : new RevisionNumber($query->cursor));

        return new JsonResponse([
            'revisions' => array_map(
                static fn(RevisionSummary $summary): array => ObjectJson::revision($summary->number, $summary->authorship, $summary->restoredFrom) + ['has_content' => $summary->hasContent],
                iterator_to_array($page->revisions),
            ),
            'next' => $page->next?->value,
        ]);
    }
}
