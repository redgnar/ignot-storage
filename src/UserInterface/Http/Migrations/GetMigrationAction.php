<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Application\Migrations\GetMigration;
use App\Application\Migrations\ProfilesOfMigration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Access\AffectedProfilesJson;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GetMigrationAction
{
    public function __construct(private GetMigration $getMigration, private ProfilesOfMigration $profilesOfMigration) {}

    #[Route('/types/{name}/migrations/{id}', name: 'get_migration', requirements: ['name' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['GET'])]
    #[OA\Get(summary: 'How far a migration is, and which access profiles it affects.')]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'The migration.', content: new OA\JsonContent(ref: '#/components/schemas/MigrationJob'))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $name, MigrationId $id): JsonResponse
    {
        $migration = ($this->getMigration)($name, $id);

        return new JsonResponse(MigrationJson::of($migration) + ['profiles' => AffectedProfilesJson::of(($this->profilesOfMigration)($migration))]);
    }
}
