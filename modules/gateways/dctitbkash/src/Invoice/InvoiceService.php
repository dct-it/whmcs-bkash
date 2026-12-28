<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Invoice;

use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Support\Logger;
use WHMCS\Database\Capsule;

/**
 * Everything this module needs from a WHMCS invoice.
 *
 * The WHMCS helpers checkCbInvoiceID() and checkCbTransID() are deliberately
 * not used: both `die()` on failure, which in a redirect flow means the
 * customer stares at a blank page immediately after paying. The checks
 * themselves are reproduced here so the caller can decide what the customer
 * sees.
 */
final class InvoiceService
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Logger $logger,
    ) {
    }

    public function find(int $invoiceId): ?object
    {
        if ($invoiceId <= 0) {
            return null;
        }

        return Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->first(['id', 'userid', 'status', 'total', 'paymentmethod', 'duedate']);
    }

    public function belongsTo(int $invoiceId, int $clientId): bool
    {
        if ($invoiceId <= 0 || $clientId <= 0) {
            return false;
        }

        return Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->where('userid', $clientId)
            ->exists();
    }

    public function isPayable(int $invoiceId): bool
    {
        $invoice = $this->find($invoiceId);

        return $invoice !== null
            && $invoice->status === 'Unpaid'
            && $this->outstanding($invoiceId) > 0;
    }

    /**
     * Amount still owed, in the invoice's own currency.
     *
     * Computed the same way WHMCS does — total minus net payments applied —
     * rather than trusting a cached column.
     */
    public function outstanding(int $invoiceId): float
    {
        $invoice = $this->find($invoiceId);

        if ($invoice === null) {
            return 0.0;
        }

        $paid = (float) Capsule::table('tblaccounts')
            ->where('invoiceid', $invoiceId)
            ->sum(Capsule::raw('amountin - amountout'));

        return round((float) $invoice->total - $paid, 2);
    }

    /** WHMCS currency code for an invoice, via its client. */
    public function currencyCode(int $invoiceId): string
    {
        $code = Capsule::table('tblinvoices')
            ->join('tblclients', 'tblclients.id', '=', 'tblinvoices.userid')
            ->join('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')
            ->where('tblinvoices.id', $invoiceId)
            ->value('tblcurrencies.code');

        return strtoupper((string) ($code ?? ''));
    }

    /**
     * Has this bKash transaction already been credited to any invoice?
     *
     * The equivalent of checkCbTransID(), minus the die().
     */
    public function transactionRecorded(string $trxId): bool
    {
        if ($trxId === '') {
            return false;
        }

        return Capsule::table('tblaccounts')
            ->where('transid', $trxId)
            ->where('gateway', Settings::GATEWAY)
            ->exists();
    }

    /**
     * Credit the invoice.
     *
     * The gateway-fee argument is zero on purpose: the bKash convenience fee is
     * charged to the customer as an invoice line item, so it is income on the
     * invoice, not a deduction from what we received. See Invoice\FeeService.
     */
    public function applyPayment(int $invoiceId, string $trxId, float $amount): bool
    {
        if (!function_exists('addInvoicePayment')) {
            return false;
        }

        addInvoicePayment($invoiceId, $trxId, $amount, 0, Settings::GATEWAY);

        $applied = $this->transactionRecorded($trxId);

        $this->logger->event('Invoice payment applied', [
            'invoice_id' => $invoiceId,
            'trx_id'     => $trxId,
            'amount'     => $amount,
            'applied'    => $applied,
        ]);

        return $applied;
    }

    public function viewUrl(int $invoiceId, array $query = []): string
    {
        $url = $this->settings->systemUrl() . 'viewinvoice.php?id=' . $invoiceId;

        if ($query !== []) {
            $url .= '&' . http_build_query($query);
        }

        return $url;
    }
}
