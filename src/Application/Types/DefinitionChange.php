<?php

declare(strict_types=1);

namespace App\Application\Types;

enum DefinitionChange: string
{
    case TypeDefined = 'type defined';

    case TypeChanged = 'type changed';

    case LookupsChanged = 'lookups changed';

    case MigrationStarted = 'migration started';

    case MigrationAbandoned = 'migration abandoned';

    case ProfileSaved = 'profile saved';

    case ProfileDeleted = 'profile deleted';
}
