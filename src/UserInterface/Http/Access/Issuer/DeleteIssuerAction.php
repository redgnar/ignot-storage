<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access\Issuer;

use App\Application\Access\Issuer\DeleteIssuer;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\WriteRequestReader;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class DeleteIssuerAction
{
    public function __construct(private DeleteIssuer $deleteIssuer, private IssuerChangeLog $log) {}

    #[Route('/issuers/{name}', name: 'delete_issuer', defaults: Door::MANAGEMENT_ONLY, methods: ['DELETE'])]
    #[OA\Delete(summary: 'Deletes an issuer. Its tokens open nothing any more.')]
    #[OA\Parameter(
        name: WriteRequestReader::CALLER,
        in: 'header',
        required: true,
        description: 'Who deletes it. It is written to the log and not checked.',
        schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1),
    )]
    #[OA\Parameter(
        name: WriteRequestReader::EXPECTED_REVISION,
        in: 'header',
        description: 'The revision the issuer has to be at. Without it, the issuer is deleted whatever was saved last.',
        schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 0),
    )]
    #[OA\Response(response: 204, description: 'The issuer is deleted.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(IssuerName $name, ChangeIssuerRequest $request): Response
    {
        ($this->deleteIssuer)($name, $request->expected);
        $this->log->deleted($name, $request->caller);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
