<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Files;

use App\Application\Access\Reader;
use App\Application\Files\DownloadFile;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Access\ReaderResolver;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class DownloadFileAction
{
    public const string ROUTE = 'download_file';

    private const int CHUNK = 65_536;

    public function __construct(private DownloadFile $downloadFile) {}

    #[Route('/files/{type}/{id}', name: self::ROUTE, requirements: ['type' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(summary: 'The bytes of a file that an object has, or had in an earlier revision.', security: ReaderResolver::SECURITY)]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: ReaderResolver::PARAMETER, in: 'query', required: false, description: 'In place of the header, a token that is "only" for this file.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'If-None-Match', in: 'header', required: false, description: 'The "ETag" of an earlier answer.', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(
        response: 200,
        description: 'The whole file, with the media type it was uploaded with.',
        headers: [
            new OA\Header(header: 'ETag', description: 'The SHA-256 of the bytes, in quotes.', schema: new OA\Schema(type: 'string')),
            new OA\Header(header: 'Content-Disposition', description: 'Always "attachment", with the name of the file.', schema: new OA\Schema(type: 'string')),
        ],
        content: new OA\MediaType(mediaType: '*/*', schema: new OA\Schema(type: 'string', format: 'binary')),
    )]
    #[OA\Response(response: 304, description: 'The caller has these bytes already.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 410, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(Reader $reader, TypeName $type, FileId $id, Request $request): Response
    {
        $download = ($this->downloadFile)($reader, $type, $id);
        // A subclass of it would not be streamed by the worker.
        $response = new StreamedResponse(headers: [
            'Content-Type' => $download->facts->mediaType->value,
            'Content-Length' => (string) $download->facts->size->value,
            'Content-Disposition' => self::disposition($download->facts->name),
            'Cache-Control' => 'private, no-cache',
            // A file can be hostile, and a browser must not run it as a page of this host.
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setEtag($download->facts->hash->value);

        if ($response->isNotModified($request)) {
            return $response;
        }

        // Before the first header is sent, so that bytes that are not there are a failure and not an empty file.
        $content = $download->open();
        $response->setCallback(static function () use ($content): void {
            while (!feof($content->stream)) {
                $bytes = fread($content->stream, self::CHUNK);

                if ($bytes === false) {
                    throw new \RuntimeException('The stored file cannot be read to its end.');
                }

                echo $bytes;
            }

            fclose($content->stream);
        });

        return $response;
    }

    private static function disposition(FileName $name): string
    {
        // For clients that do not know the other form of the name, which has every character.
        $plain = preg_replace('/[^\x20-\x7e]|%/u', '_', $name->value) ?? '';

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name->value, $plain);
    }
}
