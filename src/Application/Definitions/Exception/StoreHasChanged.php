<?php

declare(strict_types=1);

namespace App\Application\Definitions\Exception;

final class StoreHasChanged extends \RuntimeException
{
    public static function before(string $request): self
    {
        return new self(\sprintf('%s: somebody else has changed it since the plan was made, and this step was not done. Start again, and read the new plan.', $request));
    }
}
