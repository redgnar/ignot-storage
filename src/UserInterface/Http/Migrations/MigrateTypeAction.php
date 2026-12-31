<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Application\Migrations\DryRunReport;
use App\Application\Migrations\FailedObject;
use App\Application\Migrations\FindingCount;
use App\Application\Migrations\TryMigration;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use Ingot\Error\MappingError;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class MigrateTypeAction
{
    public function __construct(private TryMigration $tryMigration) {}

    #[Route('/types/{name}/migrations', name: 'migrate_type', requirements: ['name' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['POST'])]
    #[OA\Post(
        summary: 'Tries to change a type that has objects.',
        description: 'The new definition, and a step for every difference that would touch the values that are there. Only a dry run is possible so far: it changes nothing, makes the steps with the first objects by their ids, and says how many pass. It looks at 10 000 objects at most, and at fewer when 10 seconds are over.',
    )]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/Migration'))]
    #[OA\Response(response: 200, description: 'What would become of the objects.', content: new OA\JsonContent(ref: '#/components/schemas/DryRunReport'))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $name, MigrationRequest $migration): JsonResponse
    {
        return new JsonResponse(self::document(($this->tryMigration)($name, $migration)));
    }

    /** @return array<string, mixed> */
    private static function document(DryRunReport $report): array
    {
        $emptied = [];

        foreach ($report->emptied as $field => $objects) {
            $emptied[] = ['field' => $field, 'objects' => $objects];
        }

        return [
            'looked_at' => $report->lookedAt(),
            'more' => $report->more,
            'passed' => $report->passed,
            'failed' => $report->failed,
            'emptied' => $emptied,
            'findings' => array_map(static fn(FindingCount $one): array => ['field' => $one->field === '' ? null : $one->field, 'code' => $one->code, 'objects' => $one->objects], $report->findings()),
            'failed_objects' => array_map(static fn(FailedObject $one): array => [
                'id' => $one->id->value,
                'errors' => array_map(static fn(MappingError $error): array => ['pointer' => $error->pointer->toString(), 'code' => $error->code, 'message' => $error->message], $one->findings->errors),
            ], $report->failedObjects),
        ];
    }
}
