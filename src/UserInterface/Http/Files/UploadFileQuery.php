<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Files;

final readonly class UploadFileQuery
{
    public function __construct(public string $field) {}
}
