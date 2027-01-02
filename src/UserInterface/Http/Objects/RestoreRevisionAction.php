<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\LeftObjects;
use App\Application\Objects\RestoreRevision;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class RestoreRevisionAction
{
    public function __construct(private RestoreRevision $restoreRevision) {}

    #[Route('/objects/{type}/{id}/revisions/{revision}/restore', name: 'restore_revision', requirements: ['type' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['POST'])]
    #[OA\Post(
        summary: 'Gives an object the content of one of its revisions.',
        description: 'It is a change like any other, and removes no later revision. The state it replaces is a revision too. Restoring what the object already holds does not change it. With "with=deleted", everything that its last deletion took along comes back too, and the references it cleared are set again, or nothing is restored.',
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'revision', in: 'path', required: true, schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 1))]
    #[OA\Parameter(
        name: WriteRequestReader::CALLER,
        in: 'header',
        required: true,
        description: 'Who restores. It is kept with the object. ' . WriteRequestReader::OF_THE_APPLICATION,
        schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1),
    )]
    #[OA\Parameter(
        name: WriteRequestReader::EXPECTED_REVISION,
        in: 'header',
        description: 'The revision the object has to be at. Without it, the last write wins.',
        schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 0),
    )]
    #[OA\Response(response: 200, description: 'The object has the content of the revision. The answer names what its last deletion did to others and nobody has undone.', content: new OA\JsonContent(ref: '#/components/schemas/Restored'), headers: [new OA\Header(header: 'Object-Revision', description: 'The revision the object is at.', schema: new OA\Schema(type: 'integer'))])]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(
        TypeName $type,
        RestoreRevisionRequest $request,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        RestoreRevisionQuery $query = new RestoreRevisionQuery(),
    ): Response {
        $restored = ($this->restoreRevision)($type, $request->id, $request->revision, $request->caller, $request->expected, $query->with !== null);

        return new JsonResponse(['not_restored' => self::left($restored->left)], headers: ['Object-Revision' => (string) $restored->revision->value]);
    }

    /** @return list<array<string, string|list<string>>> one for each type and reason */
    private static function left(LeftObjects $objects): array
    {
        $left = [];

        foreach ($objects as $one) {
            $group = ($one->key->type->value ?? '') . ' ' . $one->reason->value;
            $left[$group] ??= ($one->key === null ? [] : ['type' => $one->key->type->value, 'ids' => []]) + ['code' => $one->reason->value, 'message' => $one->reason->message()];

            if ($one->key !== null) {
                $left[$group]['ids'][] = $one->key->id->value;
            }
        }

        return array_values($left);
    }
}
