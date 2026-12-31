<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Files;

use App\UserInterface\Http\Objects\WriteRequestReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

final readonly class UploadFileRequestResolver implements ValueResolverInterface
{
    /** @return iterable<UploadFileRequest> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== UploadFileRequest::class) {
            return [];
        }

        if (!str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'multipart/form-data')) {
            throw new UnsupportedMediaTypeHttpException('A file is sent as multipart/form-data.');
        }

        $read = new WriteRequestReader($request);
        [$id, $caller, $file] = [$read->fileId(), $read->caller(), $read->file()];

        return $id === null || $caller === null || $file === null
            ? throw $read->refusal()
            : [new UploadFileRequest($id, $caller, $file)];
    }
}
