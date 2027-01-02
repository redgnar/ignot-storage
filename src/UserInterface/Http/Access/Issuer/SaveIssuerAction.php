<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access\Issuer;

use App\Application\Access\Issuer\SaveIssuer;
use App\Domain\Access\Issuer\Document\IssuerDocument;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\WriteRequestReader;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsController]
final readonly class SaveIssuerAction
{
    public function __construct(private SaveIssuer $saveIssuer, private UrlGeneratorInterface $urls, private IssuerChangeLog $log) {}

    #[Route('/issuers/{name}', name: 'save_issuer', defaults: Door::MANAGEMENT_ONLY, methods: ['PUT'])]
    #[OA\Put(summary: 'Registers an issuer of access tokens, or replaces it as a whole.', description: 'It says with which keys the tokens of the issuer are checked, which profiles they can be for, and where the values of these profiles come from.')]
    #[OA\Parameter(
        name: WriteRequestReader::CALLER,
        in: 'header',
        required: true,
        description: 'Who registers it. It is kept and not checked.',
        schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1),
    )]
    #[OA\Parameter(
        name: WriteRequestReader::EXPECTED_REVISION,
        in: 'header',
        description: 'The revision the issuer has to be at, and 0 when there is to be none yet. Without it, the last one wins.',
        schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 0),
    )]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/IssuerDocument'))]
    #[OA\Response(
        response: 201,
        description: 'The issuer is new.',
        headers: [new OA\Header(header: 'Location', description: 'Where to read the issuer.', schema: new OA\Schema(type: 'string')), new OA\Header(header: 'Object-Revision', description: 'The revision the issuer is at.', schema: new OA\Schema(type: 'integer'))],
        content: new OA\JsonContent(required: ['name'], properties: [new OA\Property(property: 'name', type: 'string')]),
    )]
    #[OA\Response(response: 204, description: 'The issuer existed, and is what was sent.', headers: [new OA\Header(header: 'Object-Revision', description: 'The revision the issuer is at.', schema: new OA\Schema(type: 'integer'))])]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(IssuerName $name, IssuerDocument $issuer, ChangeIssuerRequest $request): Response
    {
        $saved = ($this->saveIssuer)($name, $issuer, $request->caller, $request->expected);
        $this->log->saved($name, $saved->revision, $request->caller);
        $revision = ['Object-Revision' => (string) $saved->revision->value];

        return $saved->isNew
            ? new JsonResponse(['name' => $name->value], Response::HTTP_CREATED, ['Location' => $this->urls->generate('get_issuer', ['name' => $name->value])] + $revision)
            : new Response(status: Response::HTTP_NO_CONTENT, headers: $revision);
    }
}
