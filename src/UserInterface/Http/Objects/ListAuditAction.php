<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Reader;
use App\Application\Objects\AuditEntry;
use App\Application\Objects\ListAudit;
use App\Application\PageSize;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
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
final readonly class ListAuditAction
{
    public function __construct(private ListAudit $listAudit) {}

    #[Route('/objects/{type}/{id}/audit', name: 'list_audit', requirements: ['type' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(
        summary: 'Who changed an object, when, and which of its fields. Newest first.',
        description: 'The "next" of a page is the "cursor" of the one after it.',
        security: ReaderResolver::SECURITY,
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(
        response: 200,
        description: 'One page of the audit.',
        content: new OA\JsonContent(
            required: ['entries', 'next'],
            properties: [
                new OA\Property(property: 'entries', type: 'array', items: new OA\Items(ref: '#/components/schemas/AuditEntry')),
                new OA\Property(property: 'next', description: 'Null on the last page.', type: ['integer', 'null']),
            ],
        ),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(
        Reader $reader,
        TypeName $type,
        ObjectId $id,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ListAuditQuery $query = new ListAuditQuery(),
    ): JsonResponse {
        $page = ($this->listAudit)($reader, $type, $id, new PageSize($query->limit), $query->cursor === null ? null : new ChangeNumber($query->cursor));

        return new JsonResponse([
            'entries' => array_map(self::entry(...), iterator_to_array($page->entries)),
            'next' => $page->next?->value,
        ]);
    }

    /** @return array<string, mixed> */
    private static function entry(AuditEntry $entry): array
    {
        return [
            'change' => $entry->change->value,
            'operation' => $entry->operation->value,
            'revision' => $entry->revision->value,
            'changed' => ObjectJson::authorship($entry->authorship),
            'fields' => array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($entry->fields, false)),
        ];
    }
}
