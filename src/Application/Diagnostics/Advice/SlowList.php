<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Advice;

use App\Application\Diagnostics\CountedShape;

final readonly class SlowList
{
    public function __construct(public CountedShape $list, public ListAdvice $advice) {}
}
