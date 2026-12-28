<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Enum;

enum Environment: string
{
    case Sandbox = 'sandbox';
    case Live    = 'live';

    /** The subdomain segment bKash uses for this environment. */
    public function host(): string
    {
        return $this === self::Sandbox ? 'sandbox' : 'pay';
    }

    public function isSandbox(): bool
    {
        return $this === self::Sandbox;
    }

    public static function fromParams(array $params): self
    {
        // WHMCS yesno fields arrive as 'on' or ''.
        $sandbox = !empty($params['sandbox']);

        return $sandbox ? self::Sandbox : self::Live;
    }
}
