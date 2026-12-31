<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\RestoreRevision;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class RestoreRevisionAction
{
    public function __construct(private RestoreRevision $restoreRevision) {}

    #[Route('/objects/{type}/{id}/revisions/{revision}/restore', name: 'restore_revision', requirements: ['type' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['POST'])]
    #[OA\Post(
        summary: 'Gives an object the content of one of its revisions.',
        description: 'It is a change like any other, and removes no later revision. The state it replaces is a revision too. Restoring what the object already holds does not change it.',
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'revision', in: 'path', required: true, schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 1))]
    #[OA\Parameter(
        name: WriteRequestReader::CALLER,
        in: 'header',
        required: true,
        description: 'Who restores. It is kept with the object and not checked.',
        schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1),
    )]
    #[OA\Parameter(
        name: WriteRequestReader::EXPECTED_REVISION,
        in: 'header',
        description: 'The revision the object has to be at. Without it, the last write wins.',
        schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 0),
    )]
    #[OA\Response(response: 204, description: 'The object has the content of the revision.', headers: [new OA\Header(header: 'Object-Revision', description: 'The revision the object is at.', schema: new OA\Schema(type: 'integer'))])]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $type, RestoreRevisionRequest $request): Response
    {
        $revision = ($this->restoreRevision)($type, $request->id, $request->revision, $request->caller, $request->expected);

        return new Response(status: Response::HTTP_NO_CONTENT, headers: ['Object-Revision' => (string) $revision->value]);
    }
}
