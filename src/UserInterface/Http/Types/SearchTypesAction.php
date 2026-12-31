<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\PageSize;
use App\Application\Types\SearchTypes;
use App\Application\Types\SearchWords;
use App\Application\Types\TypeSummary;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class SearchTypesAction
{
    public function __construct(private SearchTypes $searchTypes) {}

    #[Route('/types', name: 'search_types', defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(
        summary: 'Types, by name.',
        description: 'With "search", those whose name or description contains every one of its words, in any case. The "next" of a page is the "cursor" of the one after it.',
    )]
    #[OA\Response(
        response: 200,
        description: 'One page of types.',
        content: new OA\JsonContent(
            required: ['types', 'next'],
            properties: [
                new OA\Property(property: 'types', type: 'array', items: new OA\Items(
                    required: ['name', 'description', 'version'],
                    properties: [
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'description', type: 'string'),
                        new OA\Property(property: 'version', type: 'string', example: '1.0'),
                    ],
                )),
                new OA\Property(property: 'next', description: 'Null on the last page.', type: ['string', 'null']),
            ],
        ),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    public function __invoke(
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        SearchTypesQuery $query = new SearchTypesQuery(),
    ): JsonResponse {
        $page = ($this->searchTypes)(SearchWords::in($query->search), new PageSize($query->limit), ($query->cursor ?? '') === '' ? null : new TypeName($query->cursor));

        return new JsonResponse([
            'types' => array_map(
                static fn(TypeSummary $type): array => ['name' => $type->name->value, 'description' => $type->description->value, 'version' => $type->version->toString()],
                iterator_to_array($page->types),
            ),
            'next' => $page->next?->value,
        ]);
    }
}
