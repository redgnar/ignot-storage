<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Reader;
use App\Application\Objects\FollowedType;
use App\Application\Objects\ListFollowedTypes;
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
final readonly class ListFollowedTypesAction
{
    public function __construct(private ListFollowedTypes $listFollowedTypes) {}

    #[Route('/changes', name: 'list_followed_types', defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(
        summary: 'The types whose changes can be read, by name, each with its newest change.',
        description: 'A type has something new when its "last" is another one than the reader has. The "next" of a page is the "cursor" of the one after it.',
        security: ReaderResolver::SECURITY,
    )]
    #[OA\Response(
        response: 200,
        description: 'One page of types.',
        content: new OA\JsonContent(
            required: ['types', 'next'],
            properties: [
                new OA\Property(property: 'types', type: 'array', items: new OA\Items(
                    required: ['type', 'last'],
                    properties: [
                        new OA\Property(property: 'type', type: 'string'),
                        new OA\Property(property: 'last', type: 'string', example: 'v2.220'),
                    ],
                )),
                new OA\Property(property: 'next', description: 'Null on the last page.', type: ['string', 'null']),
            ],
        ),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    public function __invoke(
        Reader $reader,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ListFollowedTypesQuery $query = new ListFollowedTypesQuery(),
    ): JsonResponse {
        $page = ($this->listFollowedTypes)($reader, new PageSize($query->limit), ($query->cursor ?? '') === '' ? null : new TypeName($query->cursor));

        return new JsonResponse([
            'types' => array_map(static fn(FollowedType $type): array => ['type' => $type->name->value, 'last' => $type->last?->toString() ?? '0'], iterator_to_array($page, false)),
            'next' => $page->next?->value,
        ]);
    }
}
