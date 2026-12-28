<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Storage;

use DCTIT\Bkash\Api\Dto\PaymentResult;
use DCTIT\Bkash\Enum\PaymentState;
use Throwable;
use WHMCS\Database\Capsule;

/**
 * The module's own record of every payment it started.
 *
 * This exists so a callback can be trusted without a session: the paymentId
 * arriving from bKash is looked up here, and the stored signature/nonce prove
 * the redirect is genuine. It is also what the reconciliation cron walks.
 */
final class PaymentRepository
{
    public const TABLE = 'mod_dctitbkash_payments';

    public function create(array $attributes): int
    {
        $now = date('Y-m-d H:i:s');

        return (int) Capsule::table(self::TABLE)->insertGetId($attributes + [
            'state'      => PaymentState::Initiated->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function findByPaymentId(string $paymentId): ?object
    {
        if ($paymentId === '') {
            return null;
        }

        return Capsule::table(self::TABLE)->where('payment_id', $paymentId)->first();
    }

    public function findByTrxId(string $trxId): ?object
    {
        if ($trxId === '') {
            return null;
        }

        return Capsule::table(self::TABLE)->where('trx_id', $trxId)->first();
    }

    public function findForInvoice(int $invoiceId): array
    {
        return Capsule::table(self::TABLE)
            ->where('invoice_id', $invoiceId)
            ->orderBy('id', 'desc')
            ->get()
            ->all();
    }

    public function update(string $paymentId, array $attributes): void
    {
        Capsule::table(self::TABLE)
            ->where('payment_id', $paymentId)
            ->update($attributes + ['updated_at' => date('Y-m-d H:i:s')]);
    }

    public function setState(string $paymentId, PaymentState $state): void
    {
        $this->update($paymentId, ['state' => $state->value]);
    }

    /**
     * Record what bKash reported after execute/query.
     *
     * trx_id carries a unique index, so a concurrent callback and webhook
     * racing on the same payment cannot both write it — that is the point.
     */
    public function recordResult(PaymentResult $result, PaymentState $state, string $rawKey = 'raw_execute'): void
    {
        $attributes = [
            'state'    => $state->value,
            $rawKey    => json_encode($result->raw, JSON_UNESCAPED_SLASHES),
        ];

        if ($result->trxId !== null) {
            $attributes['trx_id'] = $result->trxId;
        }

        if ($result->customerMsisdn !== null) {
            $attributes['customer_msisdn'] = $result->customerMsisdn;
        }

        if ($result->agreementId !== null) {
            $attributes['agreement_id'] = $result->agreementId;
        }

        try {
            $this->update($result->paymentId, $attributes);
        } catch (Throwable) {
            // Almost certainly the unique trx_id index rejecting a duplicate —
            // another path already settled this transaction. Drop the trx_id
            // and keep the rest so the audit trail is not lost.
            unset($attributes['trx_id']);
            $this->update($result->paymentId, $attributes);
        }
    }

    /**
     * Atomically claim the right to credit this payment to an invoice.
     *
     * The redirect callback, the webhook and the cron can all reach the same
     * payment at once. This is a compare-and-set on `state`: exactly one caller
     * sees a non-zero affected-row count and proceeds to addInvoicePayment().
     * Losers back off. Release with releaseClaim() if the credit then fails, so
     * the cron can retry.
     */
    public function claimForSettlement(string $paymentId): bool
    {
        $affected = Capsule::table(self::TABLE)
            ->where('payment_id', $paymentId)
            ->where('state', '!=', PaymentState::Settled->value)
            ->update([
                'state'      => PaymentState::Settled->value,
                'settled_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        return $affected > 0;
    }

    public function releaseClaim(string $paymentId): void
    {
        $this->update($paymentId, [
            'state'      => PaymentState::Completed->value,
            'settled_at' => null,
        ]);
    }

    public function markSettled(string $paymentId): void
    {
        $this->update($paymentId, [
            'state'      => PaymentState::Settled->value,
            'settled_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function addRefund(string $paymentId, float $amount): void
    {
        Capsule::table(self::TABLE)
            ->where('payment_id', $paymentId)
            ->update([
                'refunded_amount' => Capsule::raw('refunded_amount + ' . number_format($amount, 2, '.', '')),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
    }

    public function findByMerchantInvoiceNumber(string $reference): ?object
    {
        if ($reference === '') {
            return null;
        }

        return Capsule::table(self::TABLE)
            ->where('merchant_invoice_number', $reference)
            ->orderBy('id', 'desc')
            ->first();
    }

    /**
     * Payments that may still be resolvable.
     *
     * Two populations with very different lifetimes:
     *
     *   Initiated  The customer may have authorised at bKash without us ever
     *              executing. Worth *executing*, not just querying — but a
     *              bKash authorisation is short-lived, so chasing one for days
     *              is thousands of pointless API calls.
     *   Completed  Money moved but the invoice was never credited. Worth
     *              chasing for far longer, because it is real money.
     *
     * Authorized is excluded: an admin resolves those by capturing.
     *
     * @param int $olderThanMinutes  Grace period so we never race an in-flight callback.
     * @param int $initiatedTtlHours How long an unfinished payment stays worth trying.
     * @param int $windowDays        How long a completed-but-uncredited payment stays worth chasing.
     */
    public function pendingForReconciliation(
        int $olderThanMinutes,
        int $initiatedTtlHours,
        int $windowDays,
        int $limit = 50
    ): array {
        $now       = time();
        $initiated = date('Y-m-d H:i:s', $now - ($initiatedTtlHours * 3600));
        $completed = date('Y-m-d H:i:s', $now - ($windowDays * 86400));

        return Capsule::table(self::TABLE)
            ->where('created_at', '<', date('Y-m-d H:i:s', $now - ($olderThanMinutes * 60)))
            ->where(static function ($query) use ($initiated, $completed): void {
                $query
                    ->where(static function ($q) use ($initiated): void {
                        $q->where('state', PaymentState::Initiated->value)
                          ->where('created_at', '>', $initiated);
                    })
                    ->orWhere(static function ($q) use ($completed): void {
                        $q->where('state', PaymentState::Completed->value)
                          ->where('created_at', '>', $completed);
                    });
            })
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    /**
     * Payments the customer never finished, past the point where bKash's
     * authorisation could still be executed.
     *
     * Only ever Initiated — a Completed row means money moved, so it must be
     * left for a human no matter how old it is.
     */
    public function staleForAbandonment(int $initiatedTtlHours, int $limit = 100): array
    {
        return Capsule::table(self::TABLE)
            ->where('state', PaymentState::Initiated->value)
            ->where('created_at', '<', date('Y-m-d H:i:s', time() - ($initiatedTtlHours * 3600)))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    /** Completed but never credited, past the reconciliation window. */
    public function strandedCompleted(int $windowDays, int $limit = 50): array
    {
        return Capsule::table(self::TABLE)
            ->where('state', PaymentState::Completed->value)
            ->where('created_at', '<', date('Y-m-d H:i:s', time() - ($windowDays * 86400)))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->all();
    }
}
