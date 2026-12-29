<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\KeepRevision;
use App\Application\Objects\ObjectDocument;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;
use App\UserInterface\Http\Problem\RequestNotValid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

final readonly class WriteObjectRequestResolver implements ValueResolverInterface
{
    /** @return iterable<WriteObjectRequest> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== WriteObjectRequest::class) {
            return [];
        }

        if ($request->getContentTypeFormat() !== 'json') {
            throw new UnsupportedMediaTypeHttpException('An object is sent as application/json.');
        }

        $document = self::document($request);
        $id = $caller = null;
        $errors = [];

        try {
            $id = new ObjectId($request->attributes->getString('id'));
        } catch (ValueNotValid $refusal) {
            $errors[] = ['parameter' => 'id', 'code' => 'path.not_valid', 'message' => $refusal->getMessage()];
        }

        try {
            $caller = new CallerIdentity($request->headers->get(WriteObjectRequest::CALLER_HEADER) ?? '');
        } catch (ValueNotValid $refusal) {
            $errors[] = ['header' => WriteObjectRequest::CALLER_HEADER, 'code' => 'header.not_valid', 'message' => $refusal->getMessage()];
        }

        $keepRevision = match ($request->headers->get(WriteObjectRequest::KEEP_REVISION_HEADER)) {
            null => KeepRevision::ByDefault,
            'true' => KeepRevision::Yes,
            'false' => KeepRevision::No,
            default => null,
        };

        if ($keepRevision === null) {
            $errors[] = ['header' => WriteObjectRequest::KEEP_REVISION_HEADER, 'code' => 'header.not_valid', 'message' => 'It is "true" or "false".'];
        }

        return $id === null || $caller === null || $keepRevision === null
            ? throw new RequestNotValid($errors)
            : [new WriteObjectRequest($id, $caller, $document, $keepRevision)];
    }

    private static function document(Request $request): ObjectDocument
    {
        try {
            // One byte more than allowed tells that there is too much, whatever the length of the rest.
            return new ObjectDocument((string) stream_get_contents($request->getContent(true), ObjectDocument::MAX_BYTES + 1));
        } catch (ValueNotValid $refusal) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $refusal->getMessage(), $refusal);
        }
    }
}
