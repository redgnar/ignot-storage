<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Door;

use App\Application\Access\Exception\AccessRefusal;
use App\Application\Access\RefusalReason;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

final class UnknownApplication extends UnauthorizedHttpException implements AccessRefusal
{
    public readonly RefusalReason $reason;

    public readonly null $profile;

    public function __construct()
    {
        parent::__construct(DoorKeeper::KEY, 'This door is for applications that are known here.');
        $this->reason = RefusalReason::UnknownApplication;
        $this->profile = null;
    }
}
