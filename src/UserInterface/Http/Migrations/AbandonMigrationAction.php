<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Application\Migrations\AbandonMigration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class AbandonMigrationAction
{
    public function __construct(private AbandonMigration $abandonMigration) {}

    #[Route('/types/{name}/migrations/{id}', name: 'abandon_migration', requirements: ['name' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['DELETE'])]
    #[OA\Delete(
        summary: 'Abandons a migration that has not switched the type yet.',
        description: 'The type stays as it is, and its objects can be written again at once. It can be sent again, and changes nothing then.',
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 204, description: 'The migration is abandoned.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $name, MigrationId $id): Response
    {
        ($this->abandonMigration)($name, $id);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
