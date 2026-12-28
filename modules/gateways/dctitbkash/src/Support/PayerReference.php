<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Support;

use Throwable;
use WHMCS\Database\Capsule;

/**
 * The identity a bKash agreement binds to.
 *
 * bKash expects something MSISDN-shaped. The client's phone number is the only
 * stable identifier we hold that means anything to them; the client id is a
 * last resort so a customer with no phone on file can still pay.
 *
 * An agreement created under one reference cannot be used for a payment quoting
 * another, and a customer may change their WHMCS phone number at any time while
 * their bKash number stays the same. So for() is only for starting something
 * new; paying with a saved wallet must use forAgreement().
 */
final class PayerReference
{
    public static function for(int $clientId): string
    {
        if ($clientId <= 0) {
            return '0';
        }

        try {
            $phone = Capsule::table('tblclients')->where('id', $clientId)->value('phonenumber');
        } catch (Throwable) {
            return (string) $clientId;
        }

        $digits = preg_replace('/\D+/', '', (string) $phone);

        return is_string($digits) && $digits !== '' ? $digits : (string) $clientId;
    }

    /** The reference a saved agreement was created under. */
    public static function forAgreement(object $agreement): string
    {
        $stored = trim((string) ($agreement->payer_reference ?? ''));

        return $stored !== '' ? $stored : self::for((int) $agreement->client_id);
    }

    /** Human-friendly label for a saved wallet. */
    public static function mask(?string $msisdn, ?string $fallback = null): string
    {
        $value = $msisdn !== null && $msisdn !== '' ? $msisdn : (string) $fallback;
        $value = preg_replace('/\D+/', '', $value) ?? '';

        // Needs at least 3 + 1 + 3 digits, otherwise the head and tail overlap
        // and the "mask" prints the whole value back — worse than useless,
        // since it also looks like a real but wrong number. A payer reference
        // that fell back to a client id lands here.
        if (strlen($value) < 8) {
            return 'bKash wallet';
        }

        return substr($value, 0, 3) . str_repeat('•', strlen($value) - 6) . substr($value, -3);
    }
}
