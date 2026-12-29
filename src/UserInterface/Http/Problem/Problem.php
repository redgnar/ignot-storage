<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Problem;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** The one format of a refusal: RFC 9457. */
final readonly class Problem
{
    /** @param list<array{pointer?: string, parameter?: string, code: string, message: string}> $errors */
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

        return new JsonResponse($body, $this->status, ['Content-Type' => 'application/problem+json'] + $headers);
    }
}
