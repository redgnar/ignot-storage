<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Problem;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** The one format of a refusal: RFC 9457. */
final readonly class Problem
{
    /** @param list<array{pointer?: string, parameter?: string, header?: string, part?: string, type?: string, field?: string, ids?: list<string>, code: string, message: string}> $errors */
    public function __construct(
        private int $status,
        private string $detail,
        private array $errors = [],
    ) {}

    /** @param array<mixed> $headers */
    public function toResponse(array $headers = []): JsonResponse
    {
        $body = ['status' => $this->status, 'title' => Response::$statusTexts[$this->status] ?? 'Error', 'detail' => $this->detail];

        if ($this->errors !== []) {
            $body['errors'] = $this->errors;
        }

        // What it quotes from the request may not be valid UTF-8.
        $json = json_encode($body, JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);

        return new JsonResponse($json, $this->status, ['Content-Type' => 'application/problem+json'] + $headers, json: true);
    }
}
