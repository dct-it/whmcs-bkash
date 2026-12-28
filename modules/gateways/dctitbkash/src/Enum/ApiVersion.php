<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Enum;

/**
 * The two live Tokenized Checkout API generations.
 *
 * These differ by far more than a URL segment — field casing, error transport
 * and the meaning of `mode` all changed — so each gets its own adapter rather
 * than a pile of conditionals. See Api\V1Adapter and Api\V2Adapter.
 */
enum ApiVersion: string
{
    case V2 = 'v2';
    case V1 = 'v1.2.0-beta';

    /** Path segment between the host and the endpoint path. */
    public function basePath(): string
    {
        return match ($this) {
            self::V2 => 'v2/tokenized-checkout',
            self::V1 => 'v1.2.0-beta/tokenized/checkout',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::V2 => 'V2 (current)',
            self::V1 => 'v1.2.0-beta (legacy)',
        };
    }

    /**
     * V2 exposes payouts and organisation balance on the tokenized product;
     * on v1 those live only under the separate (legacy) Checkout product.
     */
    public function supportsOrganizationBalance(): bool
    {
        return $this === self::V2;
    }
}
