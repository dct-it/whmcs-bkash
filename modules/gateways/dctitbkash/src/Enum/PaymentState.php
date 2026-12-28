<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Enum;

/**
 * Local lifecycle state for a payment row.
 *
 * Deliberately not bKash's `transactionStatus` — that string differs between
 * API generations and says nothing about whether WHMCS has been credited yet.
 */
enum PaymentState: string
{
    /** Created at bKash, customer has not returned. */
    case Initiated = 'initiated';
    /** bKash reports the money moved, but the invoice is not credited yet. */
    case Completed = 'completed';
    /** Money moved and the WHMCS invoice has been credited. Terminal. */
    case Settled = 'settled';
    /** Authorised only; awaiting capture (intent = authorization). */
    case Authorized = 'authorized';
    case Failed    = 'failed';
    case Cancelled = 'cancelled';
    /** Never completed and too old to matter. Terminal. */
    case Abandoned = 'abandoned';
    case Refunded  = 'refunded';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Settled, self::Failed, self::Cancelled, self::Abandoned], true);
    }

    /** States the reconciliation cron should re-query at bKash. */
    public function isPending(): bool
    {
        return in_array($this, [self::Initiated, self::Completed, self::Authorized], true);
    }
}
