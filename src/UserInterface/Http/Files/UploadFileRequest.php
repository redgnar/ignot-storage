<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Files;

use App\Application\Files\FileUpload;
use App\Domain\Files\FileId;
use App\Domain\Objects\CallerIdentity;

final readonly class UploadFileRequest
{
    public function __construct(public FileId $id, public CallerIdentity $caller, public FileUpload $file) {}
}
