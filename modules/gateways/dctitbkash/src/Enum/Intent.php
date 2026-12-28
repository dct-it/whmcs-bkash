<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Enum;

enum Intent: string
{
    case Sale          = 'sale';
    case Authorization = 'authorization';

    public function requiresCapture(): bool
    {
        return $this === self::Authorization;
    }
}
