<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access\Issuer;

use App\Application\Access\Issuer\GetIssuer;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Issuer\IssuerName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GetIssuerAction
{
    public function __construct(private GetIssuer $getIssuer, private AccessDocuments $documents) {}

    #[Route('/issuers/{name}', name: 'get_issuer', defaults: Door::MANAGEMENT_ONLY, methods: ['GET'])]
    #[OA\Get(summary: 'One issuer, as it can be sent back. What says nothing is left out.')]
    #[OA\Response(response: 200, description: 'The issuer.', headers: [new OA\Header(header: 'Object-Revision', description: 'The revision the issuer is at.', schema: new OA\Schema(type: 'integer'))], content: new OA\JsonContent(ref: '#/components/schemas/IssuerDocument'))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    public function __invoke(IssuerName $name): JsonResponse
    {
        $issuer = ($this->getIssuer)($name);

        return JsonResponse::fromJsonString($this->documents->writeIssuer($issuer), headers: ['Object-Revision' => (string) $issuer->revision->value]);
    }
}
