<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\ObjectDocument;
use App\Domain\Types\Exception\ValueNotValid;
use App\UserInterface\Http\Access\ReaderResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

final readonly class WriteObjectRequestResolver implements ValueResolverInterface
{
    public function __construct(private ReaderResolver $readers) {}

    /** @return iterable<WriteObjectRequest> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== WriteObjectRequest::class) {
            return [];
        }

        // Nothing is judged before the token.
        $reader = $this->readers->readerIfAny($request);

        if ($request->getContentTypeFormat() !== 'json') {
            throw new UnsupportedMediaTypeHttpException('An object is sent as application/json.');
        }

        $document = self::document($request);
        $read = new WriteRequestReader($request);
        [$id, $writer, $expected] = [$read->id(), $read->writer($reader), $read->expectedRevision()];

        return $id === null || $writer === null || $read->isRefused()
            ? throw $read->refusal()
            : [new WriteObjectRequest($id, $writer, $document, $expected)];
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
