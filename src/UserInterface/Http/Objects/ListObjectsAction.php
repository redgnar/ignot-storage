<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Reader;
use App\Application\Objects\ListObjects;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ShownObject;
use App\Application\PageSize;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Access\ReaderResolver;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Metrics\RequestMeter;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ListObjectsAction
{
    public const string SELECT = '"select" names what to show, separated by commas: fields, "*" for all of them, and in braces what to show of an object that a reference points at, of a structure, a list or a file ("name", "media_type", "size", "sha256"), or of the objects that depend on this one. For example: number,customer{name},items{quantity,product{name}}.';

    public function __construct(private ListObjects $listObjects, private RequestMeter $meter) {}

    #[Route('/objects/{type}', name: 'list_objects', requirements: ['type' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(
        summary: 'Objects of a type, a page at a time.',
        description: self::SELECT . ' "filter" is a condition on filterable fields, such as: status == \'open\' and total > 100, or on a part of a searchable text: title contains \'lodz\'. "sort" is "id" or a filterable field, with "-" in front for the reverse order. The "next" of a page is the "cursor" of the one after it, in the same order.',
        security: ReaderResolver::SECURITY,
    )]
    #[OA\Response(
        response: 200,
        description: 'One page of objects.',
        content: new OA\JsonContent(
            required: ['objects', 'next'],
            properties: [
                new OA\Property(property: 'objects', type: 'array', items: new OA\Items(ref: '#/components/schemas/Object')),
                new OA\Property(property: 'next', description: 'Null on the last page.', type: ['string', 'null']),
            ],
        ),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(
        Reader $reader,
        TypeName $type,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ListObjectsQuery $query = new ListObjectsQuery(),
    ): JsonResponse {
        $page = ($this->listObjects)($reader, $type, new ListParameters($query->select, $query->filter, $query->sort, $query->cursor, new PageSize($query->limit)));
        $this->meter->page($page);

        return ObjectJson::response([
            'objects' => array_map(static fn(ShownObject $object): array => ObjectJson::of($object), iterator_to_array($page->objects)),
            'next' => $page->next,
        ]);
    }
}
