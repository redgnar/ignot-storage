<?php

declare(strict_types=1);

namespace App\UserInterface\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

final class JsonBody
{
    /** @param string $what such as "A profile" */
    public static function of(Request $request, string $what, int $maxBytes): string
    {
        if ($request->getContentTypeFormat() !== 'json') {
            throw new UnsupportedMediaTypeHttpException($what . ' is sent as application/json.');
        }

        // One byte more than allowed tells that there is too much, whatever the length of the rest.
        $body = (string) stream_get_contents($request->getContent(true), $maxBytes + 1);

        if (\strlen($body) > $maxBytes) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, \sprintf('%s has at most %d bytes.', $what, $maxBytes));
        }

        return $body;
    }
}
