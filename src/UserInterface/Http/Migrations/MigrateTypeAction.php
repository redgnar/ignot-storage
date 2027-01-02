<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Application\Migrations\DryRunReport;
use App\Application\Migrations\FindingCount;
use App\Application\Migrations\StartMigration;
use App\Application\Migrations\TryMigration;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Access\AffectedProfilesJson;
use App\UserInterface\Http\CallerResolver;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\WriteRequestReader;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsController]
final readonly class MigrateTypeAction
{
    public function __construct(private TryMigration $tryMigration, private StartMigration $startMigration, private UrlGeneratorInterface $urls) {}

    #[Route('/types/{name}/migrations', name: 'migrate_type', requirements: ['name' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['POST'])]
    #[OA\Post(
        summary: 'Changes a type that has objects, or tries it.',
        description: 'The new definition, and a step for every difference that would touch the values that are there. The answer names the job that does it. From then on the objects of the type can only be read, until the job has switched the type to the new version or is abandoned. With "dry_run" nothing is changed: it makes the steps with the first objects by their ids, 10 000 at most and fewer when 10 seconds are over, and says how many pass.',
    )]
    #[OA\Parameter(name: WriteRequestReader::EXPECTED_VERSION, in: 'header', description: 'The version the type has to be at, also for a dry run.', schema: new OA\Schema(type: 'string', example: '2.1'))]
    #[OA\Parameter(name: WriteRequestReader::CALLER, in: 'header', description: CallerResolver::MEANING, schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/Migration'))]
    #[OA\Response(response: 200, description: 'What would become of the objects.', content: new OA\JsonContent(ref: '#/components/schemas/DryRunReport'))]
    #[OA\Response(
        response: 202,
        description: 'The migration waits for the command that runs it.',
        headers: [new OA\Header(header: 'Location', description: 'Where to read how far it is.', schema: new OA\Schema(type: 'string'))],
        content: new OA\JsonContent(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid')]),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $name, MigrationRequest $migration, ?ExpectedVersion $expected, ?CallerIdentity $caller): JsonResponse
    {
        if ($migration->dryRun) {
            return new JsonResponse(self::document(($this->tryMigration)($name, $migration, $expected)));
        }

        $id = ($this->startMigration)($name, $migration, $expected, $caller)->value;

        return new JsonResponse(['id' => $id], Response::HTTP_ACCEPTED, ['Location' => $this->urls->generate('get_migration', ['name' => $name->value, 'id' => $id])]);
    }

    /** @return array<string, mixed> */
    private static function document(DryRunReport $report): array
    {
        return [
            'looked_at' => $report->lookedAt(),
            'more' => $report->more,
            'passed' => $report->passed,
            'failed' => $report->failed,
            'emptied' => MigrationJson::emptied($report->emptied),
            'findings' => array_map(static fn(FindingCount $one): array => ['field' => $one->field === '' ? null : $one->field, 'code' => $one->code, 'objects' => $one->objects], $report->findings()),
            'failed_objects' => MigrationJson::failedObjects($report->failedObjects),
            'profiles' => AffectedProfilesJson::of($report->profiles),
        ];
    }
}
