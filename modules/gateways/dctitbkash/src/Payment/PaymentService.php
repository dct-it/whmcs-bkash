<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Payment;

use DCTIT\Bkash\Api\BkashApi;
use DCTIT\Bkash\Api\Dto\CreatePaymentRequest;
use DCTIT\Bkash\Api\Dto\PaymentResult;
use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Enum\PaymentState;
use DCTIT\Bkash\Exception\ApiException;
use DCTIT\Bkash\Exception\ConfigurationException;
use DCTIT\Bkash\Exception\TransportException;
use DCTIT\Bkash\Invoice\FeeService;
use DCTIT\Bkash\Invoice\InvoiceService;
use DCTIT\Bkash\Storage\PaymentRepository;
use DCTIT\Bkash\Support\Lang;
use DCTIT\Bkash\Support\Logger;
use DCTIT\Bkash\Support\Nonce;
use DCTIT\Bkash\Support\PayerReference;

/**
 * Orchestrates the payment lifecycle.
 *
 * settle() is the single entry point for confirming a payment, shared by the
 * customer redirect, the webhook and the reconciliation cron. It is idempotent
 * and safe to call concurrently.
 */
final class PaymentService
{
    private const CURRENCY = 'BDT';

    public function __construct(
        private readonly Settings $settings,
        private readonly BkashApi $api,
        private readonly PaymentRepository $payments,
        private readonly InvoiceService $invoices,
        private readonly FeeService $fees,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Create a payment at bKash and return the URL to send the customer to.
     *
     * @param object|null $agreement A saved wallet's row, already checked with
     *                               AgreementService::resolveOwned()
     *
     * @throws ConfigurationException when the invoice cannot be paid by bKash
     * @throws ApiException|TransportException
     */
    public function start(int $invoiceId, int $clientId, ?object $agreement = null): string
    {
        // Re-sync the fee first: this is the last moment before the amount is
        // fixed, so whatever the invoice says now is what we charge.
        $this->fees->sync($invoiceId);

        $invoice = $this->invoices->find($invoiceId);

        if ($invoice === null || $invoice->status !== 'Unpaid') {
            throw new ConfigurationException(Lang::get('already_paid'));
        }

        $currency = $this->invoices->currencyCode($invoiceId);

        // Sending a non-BDT figure with currency:BDT would silently charge the
        // wrong amount, so refuse rather than guess a conversion.
        if ($currency !== '' && $currency !== self::CURRENCY) {
            throw new ConfigurationException(Lang::get('currency_mismatch'));
        }

        $balance = $this->invoices->outstanding($invoiceId);

        if ($balance <= 0) {
            throw new ConfigurationException(Lang::get('nothing_to_pay'));
        }

        // Where the fee lives depends on the WHMCS version. On 8.x it is
        // already a line item, so the balance includes it. On 9.0+ invoices
        // are immutable, so it is added here as a surcharge instead — and must
        // not be double-counted.
        $amount = $balance + $this->fees->surchargeFor($balance);

        $nonce     = Nonce::generate();
        $reference = $this->merchantInvoiceNumber($invoiceId);

        // A saved wallet only works with the reference it was created under,
        // which is not necessarily the client's phone number today.
        $agreementId = $agreement !== null ? (string) $agreement->agreement_id : null;
        $payer       = $agreement !== null
            ? PayerReference::forAgreement($agreement)
            : PayerReference::for($clientId);

        $result = $this->api->createPayment(new CreatePaymentRequest(
            amount: number_format($amount, 2, '.', ''),
            merchantInvoiceNumber: $reference,
            callbackUrl: $this->callbackUrl($invoiceId, $nonce),
            payerReference: $payer,
            intent: $this->settings->intent(),
            currency: self::CURRENCY,
            agreementId: $agreementId,
        ));

        if ($result->bkashUrl === null || $result->paymentId === '') {
            throw new ConfigurationException(Lang::get('gateway_unavailable'));
        }

        $this->payments->create([
            'payment_id'              => $result->paymentId,
            'invoice_id'              => $invoiceId,
            'client_id'               => $clientId,
            'agreement_id'            => $agreementId,
            'payer_reference'         => $payer,
            'merchant_invoice_number' => $reference,
            'signature'               => $result->signature,
            'nonce'                   => $nonce,
            // The invoice balance, not the charged total: this is what gets
            // credited on settlement. The surcharge is consumed by bKash's cut.
            'amount'                  => number_format($balance, 2, '.', ''),
            'currency'                => self::CURRENCY,
            'intent'                  => $this->settings->intent()->value,
            'api_version'             => $this->api->version()->value,
            'raw_create'              => json_encode($result->raw, JSON_UNESCAPED_SLASHES),
        ]);

        return $result->bkashUrl;
    }

    /**
     * Confirm a payment and credit the invoice. Idempotent.
     *
     * @param bool $executeFirst False when the caller already knows the payment
     *                           completed (webhook, cron) and only needs the
     *                           authoritative state.
     */
    public function settle(string $paymentId, bool $executeFirst = true): SettlementResult
    {
        $row = $this->payments->findByPaymentId($paymentId);

        if ($row === null) {
            $this->logger->event('Settle called for unknown payment', ['payment_id' => $paymentId]);

            return SettlementResult::failed(0, 'invalid_request');
        }

        $invoiceId = (int) $row->invoice_id;

        if ($row->state === PaymentState::Settled->value) {
            return SettlementResult::alreadySettled($invoiceId, $row->trx_id);
        }

        try {
            $result = $this->resolve($paymentId, $executeFirst);
        } catch (ApiException $e) {
            $this->payments->setState($paymentId, PaymentState::Failed);
            $this->logger->transaction([
                'payment_id' => $paymentId,
                'invoice_id' => $invoiceId,
                'error'      => $e->error()->toArray(),
            ], 'Failed');

            return SettlementResult::failed($invoiceId, 'payment_failed', $e->code());
        } catch (TransportException $e) {
            // State at bKash is unknown. Leave the row pending so the cron
            // retries — never record this as a failure.
            $this->logger->event('Settle unreachable, leaving pending', [
                'payment_id' => $paymentId,
                'error'      => $e->getMessage(),
            ]);

            return SettlementResult::pending($invoiceId);
        }

        return $this->apply($row, $result);
    }

    /**
     * Get bKash's verdict.
     *
     * Execute is the normal path, but it is not idempotent-friendly: a repeat
     * call returns 2062, and a timeout leaves the outcome unknown. Query is the
     * authoritative fallback in both cases — without it, a payment that
     * succeeded at bKash but whose response was lost is never recovered.
     */
    private function resolve(string $paymentId, bool $executeFirst): PaymentResult
    {
        if (!$executeFirst) {
            return $this->api->queryPayment($paymentId);
        }

        try {
            return $this->api->executePayment($paymentId);
        } catch (ApiException $e) {
            $this->logger->event('Execute rejected, querying instead', [
                'payment_id' => $paymentId,
                'code'       => $e->code(),
            ]);

            return $this->api->queryPayment($paymentId);
        } catch (TransportException $e) {
            $this->logger->event('Execute unreachable, querying instead', [
                'payment_id' => $paymentId,
                'error'      => $e->getMessage(),
            ]);

            return $this->api->queryPayment($paymentId);
        }
    }

    private function apply(object $row, PaymentResult $result): SettlementResult
    {
        $paymentId = (string) $row->payment_id;
        $invoiceId = (int) $row->invoice_id;

        if ($result->isAuthorized()) {
            $this->payments->recordResult($result, PaymentState::Authorized);

            return SettlementResult::authorized($invoiceId, $result->trxId);
        }

        if ($result->isInitiated()) {
            return SettlementResult::pending($invoiceId);
        }

        if (!$result->isCompleted()) {
            $this->payments->recordResult($result, PaymentState::Failed);

            return SettlementResult::failed($invoiceId);
        }

        $trxId = $result->trxId;

        if ($trxId === null || $trxId === '') {
            // Completed without a transaction id is not something we can credit
            // safely; leave it for a human.
            $this->payments->recordResult($result, PaymentState::Completed);
            $this->logger->transaction([
                'payment_id' => $paymentId,
                'invoice_id' => $invoiceId,
                'note'       => 'Completed at bKash but no trxID returned',
                'raw'        => $result->raw,
            ], 'Completed');

            return SettlementResult::pending($invoiceId);
        }

        $this->payments->recordResult($result, PaymentState::Completed);

        // Someone already credited this transaction.
        if ($this->invoices->transactionRecorded($trxId)) {
            $this->payments->markSettled($paymentId);

            return SettlementResult::alreadySettled($invoiceId, $trxId);
        }

        // Exactly one caller wins this; the rest see the payment as settled.
        if (!$this->payments->claimForSettlement($paymentId)) {
            return SettlementResult::alreadySettled($invoiceId, $trxId);
        }

        $paid     = $result->amountAsFloat();
        $expected = (float) $row->amount;

        // Credit the invoice balance, capped at what actually arrived.
        //
        // In surcharge mode bKash charges MORE than the invoice — the extra is
        // its own cut, not money owed to the invoice. Crediting the charged
        // figure overpays and makes WHMCS raise a debit note for the
        // difference. If bKash took less than expected, credit only what came
        // in and let the invoice stay part-paid.
        $credit  = min($paid, $expected);
        $applied = $this->invoices->applyPayment($invoiceId, $trxId, $credit);

        if (!$applied) {
            $this->payments->releaseClaim($paymentId);
            $this->logger->transaction([
                'payment_id' => $paymentId,
                'invoice_id' => $invoiceId,
                'trx_id'     => $trxId,
                'note'       => 'addInvoicePayment did not record the payment',
            ], 'Error');

            return SettlementResult::failed($invoiceId, 'unexpected');
        }

        $this->logger->transaction([
            'payment_id'    => $paymentId,
            'invoice_id'    => $invoiceId,
            'trx_id'        => $trxId,
            'charged'       => $paid,
            'credited'      => $credit,
            'surcharge'     => round($paid - $credit, 2),
            'customer'      => $result->customerMsisdn,
            'api_version'   => $this->api->version()->value,
        ], 'Successful');

        if ($paid + 0.005 < $expected) {
            $this->logger->event('Underpayment', [
                'invoice_id' => $invoiceId,
                'paid'       => $paid,
                'expected'   => $expected,
            ]);

            return SettlementResult::underpaid($invoiceId, $trxId);
        }

        return SettlementResult::settled($invoiceId, $trxId);
    }

    /** Record a customer-abandoned or bKash-rejected return. */
    public function markAbandoned(string $paymentId, PaymentState $state): void
    {
        $row = $this->payments->findByPaymentId($paymentId);

        if ($row === null || $row->state === PaymentState::Settled->value) {
            return;
        }

        $this->payments->setState($paymentId, $state);
    }

    public function callbackUrl(int $invoiceId, string $nonce): string
    {
        return $this->settings->callbackUrl() . '?' . http_build_query([
            'inv' => $invoiceId,
            'n'   => $nonce,
        ]);
    }

    /**
     * Unique, traceable reference shown on bKash's merchant portal.
     *
     * Sequential per invoice rather than random, so a failed first attempt and
     * its retry can be told apart when reconciling by hand.
     */
    private function merchantInvoiceNumber(int $invoiceId): string
    {
        $attempt = count($this->payments->findForInvoice($invoiceId)) + 1;

        return sprintf('INV%d-%d', $invoiceId, $attempt);
    }
}
