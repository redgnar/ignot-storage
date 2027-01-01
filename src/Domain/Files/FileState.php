<?php

declare(strict_types=1);

namespace App\Domain\Files;

enum FileState: string
{
    /** Its bytes may be in the storage, in whole, in part or not at all. */
    case Uploading = 'uploading';
    case Stored = 'stored';
    /** Its field went with a migration. It can be read as long as the former tables are there, but not be named again. */
    case Left = 'left';
    /** Nobody can have it any more. Its bytes go later. */
    case Removing = 'removing';
}
