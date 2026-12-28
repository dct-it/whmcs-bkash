<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Payment;

use DCTIT\Bkash\Api\BkashApi;
use DCTIT\Bkash\Enum\PaymentState;
use DCTIT\Bkash\Exception\ApiException;
use DCTIT\Bkash\Exception\TransportException;
use DCTIT\Bkash\Storage\PaymentRepository;
use DCTIT\Bkash\Support\Lang;
use DCTIT\Bkash\Support\Logger;

/**
 * Refunds, full and partial.
 *
 * Returns the array shape WHMCS expects from a gateway's _refund function.
 * Every path returns — the old module had two branches that called their
 * result builder without returning it, so WHMCS received null and reported
 * nothing at all.
 */
final class RefundService
{
    public function __construct(
        private readonly BkashApi $api,
        private readonly PaymentRepository $payments,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @return array{status:string, rawdata:mixed, transid?:string, fees?:float, declinereason?:string}
     */
    public function refund(string $trxId, float $amount, int $invoiceId = 0): array
    {
        $row = $this->payments->findByTrxId($trxId);

        if ($row === null) {
            return $this->declined(
                sprintf('%s (transaction %s)', Lang::get('refund_no_record'), $trxId),
                ['trx_id' => $trxId]
            );
        }

        $alreadyRefunded = (float) $row->refunded_amount;
        $refundable      = round((float) $row->amount - $alreadyRefunded, 2);

        if ($amount <= 0) {
            $amount = $refundable;
        }

        // Guard the partial-refund total. bKash would reject an over-refund
        // anyway, but failing here gives the admin a comprehensible message
        // and costs no API call.
        if ($amount - 0.005 > $refundable) {
            return $this->declined(
                sprintf(
                    'bKash refund declined: you asked to refund %s BDT but only %s BDT is refundable '
                    . 'on transaction %s (original %s BDT, already refunded %s BDT).',
                    number_format($amount, 2),
                    number_format($refundable, 2),
                    $trxId,
                    number_format((float) $row->amount, 2),
                    number_format($alreadyRefunded, 2)
                ),
                [
                    'trx_id'           => $trxId,
                    'requested'        => $amount,
                    'refundable'       => $refundable,
                    'original_amount'  => (float) $row->amount,
                    'already_refunded' => $alreadyRefunded,
                ]
            );
        }

        try {
            $result = $this->api->refund(
                paymentId: (string) $row->payment_id,
                trxId: $trxId,
                amount: number_format($amount, 2, '.', ''),
                sku: $invoiceId > 0 ? 'INV' . $invoiceId : 'INV' . $row->invoice_id,
                reason: 'Refund for invoice #' . ($invoiceId > 0 ? $invoiceId : $row->invoice_id),
            );
        } catch (ApiException $e) {
            $this->logger->transaction([
                'trx_id'     => $trxId,
                'payment_id' => $row->payment_id,
                'amount'     => $amount,
                'error'      => $e->error()->toArray(),
            ], 'Refund Failed');

            return $this->declined(Lang::bkashError($e->error()), $e->error()->raw);
        } catch (TransportException $e) {
            // Unknown outcome — do not record a refund that may not exist.
            return $this->error($e->getMessage());
        }

        if (!$result->isCompleted()) {
            // bKash accepted it but has not finished. Report as error rather
            // than success so WHMCS does not record a refund that may reverse.
            return $this->error(
                'bKash has not confirmed the refund yet. Check the refund status before retrying.',
                $result->raw
            );
        }

        $this->payments->addRefund((string) $row->payment_id, $amount);

        if ($amount + 0.005 >= $refundable) {
            $this->payments->setState((string) $row->payment_id, PaymentState::Refunded);
        }

        $this->logger->transaction([
            'trx_id'        => $trxId,
            'refund_trx_id' => $result->refundTrxId,
            'amount'        => $amount,
            'invoice_id'    => $row->invoice_id,
        ], 'Refunded');

        return [
            'status'  => 'success',
            'rawdata' => $result->raw,
            // WHMCS needs a distinct id for the refund transaction; fall back
            // to a derived one so it never collides with the original.
            'transid' => $result->refundTrxId ?? ($trxId . '-R'),
            'fees'    => 0,
        ];
    }

    /** Ask bKash whether a refund went through. */
    public function status(string $trxId): array
    {
        $row = $this->payments->findByTrxId($trxId);

        if ($row === null) {
            return $this->declined(Lang::get('refund_no_record'));
        }

        try {
            $result = $this->api->refundStatus((string) $row->payment_id, $trxId);
        } catch (ApiException $e) {
            return $this->declined(Lang::bkashError($e->error()), $e->error()->raw);
        } catch (TransportException $e) {
            return $this->error($e->getMessage());
        }

        return [
            'status'  => $result->isCompleted() ? 'success' : 'declined',
            'rawdata' => $result->raw,
            'transid' => $result->refundTrxId ?? '',
            'fees'    => 0,
        ];
    }

    /**
     * WHMCS shows only a generic "check the gateway log for more details" on a
     * declined refund, so the reason has to reach the gateway log or the admin
     * has nowhere to look. Local pre-flight declines never touch the API and
     * so were not being logged at all.
     */
    private function declined(string $reason, mixed $raw = null): array
    {
        $this->logger->transaction(
            is_array($raw) ? $raw + ['reason' => $reason] : ['reason' => $reason],
            'Refund Declined'
        );

        return [
            'status'        => 'declined',
            'declinereason' => $reason,
            'rawdata'       => $raw ?? $reason,
        ];
    }

    private function error(string $reason, mixed $raw = null): array
    {
        $this->logger->transaction(['reason' => $reason], 'Refund Error');

        return [
            'status'  => 'error',
            'rawdata' => $raw ?? $reason,
        ];
    }
}
