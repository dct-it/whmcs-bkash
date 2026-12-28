<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Support;

/**
 * Single-use tokens for the return-from-bKash URL.
 *
 * A random value is generated at create time, stored on the payment row and
 * placed in the callback URL. On return we compare what came back with what we
 * stored. That is stronger than an HMAC — there is nothing to forge, only to
 * guess — and, crucially, it needs no session, so a customer whose cookie was
 * dropped during the redirect still gets their invoice credited.
 *
 * This sits alongside bKash's own `signature`, which is only ~10 characters.
 * Both must match.
 */
final class Nonce
{
    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Constant-time comparison; both values may be attacker-supplied. */
    public static function matches(?string $expected, ?string $given): bool
    {
        if ($expected === null || $expected === '' || $given === null || $given === '') {
            return false;
        }

        return hash_equals($expected, $given);
    }
}
