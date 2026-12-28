<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api\Dto;

/**
 * Normalised payment payload.
 *
 * Absorbs the V1→V2 casing change (paymentID→paymentId, trxID→trxId,
 * agreementID→agreementId) so nothing above the adapters has to know which
 * generation answered.
 */
final class PaymentResult
{
    public function __construct(
        public readonly string $paymentId,
        public readonly ?string $bkashUrl = null,
        public readonly ?string $trxId = null,
        public readonly ?string $agreementId = null,
        public readonly ?string $signature = null,
        public readonly ?string $transactionStatus = null,
        public readonly ?string $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $merchantInvoiceNumber = null,
        public readonly ?string $payerReference = null,
        public readonly ?string $customerMsisdn = null,
        public readonly ?string $verificationStatus = null,
        public readonly array $raw = [],
    ) {
    }

    /** @param array<string,mixed> $body */
    public static function fromArray(array $body): self
    {
        return new self(
            paymentId: (string) self::pick($body, 'paymentId', 'paymentID'),
            bkashUrl: self::nullableString($body['bkashURL'] ?? null),
            trxId: self::nullableString(self::pick($body, 'trxId', 'trxID')),
            agreementId: self::nullableString(self::pick($body, 'agreementId', 'agreementID')),
            signature: self::signature($body),
            transactionStatus: self::nullableString($body['transactionStatus'] ?? null),
            amount: self::nullableString($body['amount'] ?? null),
            currency: self::nullableString($body['currency'] ?? null),
            merchantInvoiceNumber: self::nullableString($body['merchantInvoiceNumber'] ?? null),
            payerReference: self::nullableString($body['payerReference'] ?? null),
            customerMsisdn: self::nullableString($body['customerMsisdn'] ?? null),
            verificationStatus: self::nullableString($body['verificationStatus'] ?? null),
            raw: $body,
        );
    }

    /** bKash considers the money moved. */
    public function isCompleted(): bool
    {
        return strcasecmp((string) $this->transactionStatus, 'Completed') === 0;
    }

    /** Authorised but not captured — only possible with intent=authorization. */
    public function isAuthorized(): bool
    {
        return strcasecmp((string) $this->transactionStatus, 'Authorized') === 0;
    }

    /** Created but the customer has not finished authenticating. */
    public function isInitiated(): bool
    {
        return strcasecmp((string) $this->transactionStatus, 'Initiated') === 0;
    }

    public function amountAsFloat(): float
    {
        return (float) ($this->amount ?? 0);
    }

    /**
     * bKash's per-payment callback signature.
     *
     * V2 returns it as a top-level field. v1 does not — it only appears as a
     * query parameter inside successCallbackURL, so dig it out of there.
     * Without this fallback the callback authenticity check would silently
     * degrade to "no signature" on every v1 merchant.
     */
    public static function signature(array $body): ?string
    {
        if (!empty($body['signature'])) {
            return (string) $body['signature'];
        }

        foreach (['successCallbackURL', 'failureCallbackURL', 'cancelledCallbackURL'] as $key) {
            if (empty($body[$key])) {
                continue;
            }

            $query = parse_url((string) $body[$key], PHP_URL_QUERY);

            if (!is_string($query) || $query === '') {
                continue;
            }

            parse_str($query, $parts);

            if (!empty($parts['signature'])) {
                return (string) $parts['signature'];
            }
        }

        return null;
    }

    private static function pick(array $body, string ...$keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($body[$key]) && $body[$key] !== '') {
                return (string) $body[$key];
            }
        }

        return null;
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
