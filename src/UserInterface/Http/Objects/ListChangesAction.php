<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\ChangeOperation;
use App\Application\Objects\ListChanges;
use App\Application\Objects\ObjectChange;
use App\Application\PageSize;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\TypeName;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ListChangesAction
{
    public function __construct(private ListChanges $listChanges) {}

    #[Route('/changes/{type}', name: 'list_changes', requirements: ['type' => TypeName::PATTERN], methods: ['GET'])]
    #[OA\Get(
        summary: 'What changed in a type after a change its reader has already seen, oldest first.',
        description: 'The "last" of an answer is the "after" of the next request. An answer without changes means that there is nothing new.',
    )]
    #[OA\Response(
        response: 200,
        description: 'The next changes.',
        content: new OA\JsonContent(
            required: ['changes', 'last'],
            properties: [
                new OA\Property(property: 'changes', type: 'array', items: new OA\Items(
                    required: ['change', 'operation', 'id', 'at'],
                    properties: [
                        new OA\Property(property: 'change', type: 'integer', description: 'The number of the change, among those of the type.'),
                        new OA\Property(property: 'operation', type: 'string', enum: ChangeOperation::class),
                        new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'The object that changed.'),
                        new OA\Property(property: 'at', type: 'string', format: 'date-time'),
                    ],
                )),
                new OA\Property(property: 'last', type: 'integer', description: 'The number of the last change that was answered, or the "after" that was sent.'),
            ],
        ),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    public function __invoke(
        TypeName $type,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ListChangesQuery $query = new ListChangesQuery(),
    ): JsonResponse {
        $changes = ($this->listChanges)($type, new PageSize($query->limit), $query->after === 0 ? null : new ChangeNumber($query->after));

        return new JsonResponse([
            'changes' => array_map(static fn(ObjectChange $change): array => [
                'change' => $change->number->value,
                'operation' => $change->operation->value,
                'id' => $change->id->value,
                'at' => ObjectJson::moment($change->at),
            ], iterator_to_array($changes)),
            'last' => $changes->last()->number->value ?? $query->after,
        ]);
    }
}
