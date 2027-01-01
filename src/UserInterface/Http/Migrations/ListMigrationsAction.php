<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Application\Migrations\ListMigrations;
use App\Domain\Migrations\Migration;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ListMigrationsAction
{
    public function __construct(private ListMigrations $listMigrations) {}

    #[Route('/types/{name}/migrations', name: 'list_migrations', requirements: ['name' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['GET'])]
    #[OA\Get(summary: 'All migrations of a type, the newest first.')]
    #[OA\Response(response: 200, description: 'The migrations, also those that were abandoned.', content: new OA\JsonContent(
        required: ['migrations'],
        properties: [new OA\Property(property: 'migrations', type: 'array', items: new OA\Items(ref: '#/components/schemas/MigrationJob'))],
    ))]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $name): JsonResponse
    {
        return new JsonResponse(['migrations' => array_map(static fn(Migration $one): array => MigrationJson::of($one), iterator_to_array(($this->listMigrations)($name), false))]);
    }
}
