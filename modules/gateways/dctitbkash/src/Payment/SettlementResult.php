<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Payment;

use DCTIT\Bkash\Enum\PaymentState;

/**
 * Outcome of trying to settle one payment.
 *
 * The same object is produced whether settlement was driven by the customer's
 * redirect, the webhook or the reconciliation cron, so all three can share one
 * code path and one set of log entries.
 */
final class SettlementResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly PaymentState $state,
        public readonly string $messageKey,
        public readonly int $invoiceId = 0,
        public readonly ?string $trxId = null,
        public readonly ?string $errorCode = null,
    ) {
    }

    public static function settled(int $invoiceId, string $trxId): self
    {
        return new self(true, PaymentState::Settled, 'paid', $invoiceId, $trxId);
    }

    /** Already credited — a duplicate callback, not an error. */
    public static function alreadySettled(int $invoiceId, ?string $trxId = null): self
    {
        return new self(true, PaymentState::Settled, 'already_paid', $invoiceId, $trxId);
    }

    /** Authorised but not captured; the invoice stays open until capture. */
    public static function authorized(int $invoiceId, ?string $trxId = null): self
    {
        return new self(true, PaymentState::Authorized, 'pending_review', $invoiceId, $trxId);
    }

    /** bKash has not reached a verdict yet; the cron will chase it. */
    public static function pending(int $invoiceId): self
    {
        return new self(false, PaymentState::Initiated, 'pending_review', $invoiceId);
    }

    public static function cancelled(int $invoiceId): self
    {
        return new self(false, PaymentState::Cancelled, 'payment_cancelled', $invoiceId);
    }

    public static function failed(int $invoiceId, string $messageKey = 'payment_failed', ?string $errorCode = null): self
    {
        return new self(false, PaymentState::Failed, $messageKey, $invoiceId, null, $errorCode);
    }

    /**
     * Money arrived but less than the invoice needed. The payment is recorded
     * for what was actually received; the invoice stays partly unpaid.
     */
    public static function underpaid(int $invoiceId, string $trxId): self
    {
        return new self(true, PaymentState::Settled, 'underpaid', $invoiceId, $trxId);
    }
}
