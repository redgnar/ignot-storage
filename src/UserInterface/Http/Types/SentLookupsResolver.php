<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Types\SentLookups;
use App\Domain\Types\Exception\ValueNotValid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

final readonly class SentLookupsResolver implements ValueResolverInterface
{
    /** @return iterable<SentLookups> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== SentLookups::class) {
            return [];
        }

        if ($request->getContentTypeFormat() !== 'json') {
            throw new UnsupportedMediaTypeHttpException('Lookups are sent as application/json.');
        }

        try {
            // One byte more than allowed tells that there is too much, whatever the length of the rest.
            return [new SentLookups((string) stream_get_contents($request->getContent(true), SentLookups::MAX_BYTES + 1))];
        } catch (ValueNotValid $refusal) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $refusal->getMessage(), $refusal);
        }
    }
}
