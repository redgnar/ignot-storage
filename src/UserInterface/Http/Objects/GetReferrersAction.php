<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Reader;
use App\Application\Objects\GetReferrers;
use App\Application\Objects\ObjectReferrers;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\OnDelete;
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
final readonly class GetReferrersAction
{
    public function __construct(private GetReferrers $getReferrers) {}

    #[Route('/objects/{type}/{id}/referrers', name: 'get_referrers', requirements: ['type' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(
        summary: 'What points at an object, and what its deletion would do to it.',
        description: 'The objects are named field by field. All of those of one type are a list with a filter, such as "customer == \'…\'".',
        security: ReaderResolver::SECURITY,
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'Every field that can point at the object.', content: new OA\JsonContent(
        required: ['referrers'],
        properties: [new OA\Property(property: 'referrers', type: 'array', items: new OA\Items(
            required: ['type', 'field', 'on_delete', 'ids'],
            properties: [
                new OA\Property(property: 'type', type: 'string'),
                new OA\Property(property: 'field', type: 'string'),
                new OA\Property(property: 'on_delete', type: 'string', enum: OnDelete::class),
                new OA\Property(property: 'ids', description: 'The first ' . ObjectReferrers::NAMED . ' of them.', type: 'array', items: new OA\Items(type: 'string', format: 'uuid')),
            ],
            type: 'object',
        ))],
    ))]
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
        EmptyQuery $query = new EmptyQuery(),
    ): JsonResponse {
        $referrers = [];

        foreach (($this->getReferrers)($reader, $type, $id) as $found) {
            $referrers[] = [
                'type' => $found->field->type->definition->name->value,
                'field' => $found->field->field->path(),
                'on_delete' => $found->field->onDelete->value,
                'ids' => array_map(static fn(ObjectId $one): string => $one->value, iterator_to_array($found->ids, false)),
            ];
        }

        return new JsonResponse(['referrers' => $referrers]);
    }
}
