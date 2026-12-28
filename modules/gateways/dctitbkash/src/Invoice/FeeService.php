<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Invoice;

use DCTIT\Bkash\Api\KeyValueStore;
use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Support\Logger;
use DCTIT\Bkash\Support\Whmcs;
use Throwable;
use WHMCS\Database\Capsule;

/**
 * Keeps the bKash convenience fee on the invoice as a real line item.
 *
 * A line item rather than a hidden surcharge means the customer sees what they
 * are paying before they commit, the amount charged at bKash is simply the
 * invoice balance, and the fee appears in WHMCS reporting as income. It also
 * has to disappear the moment the invoice stops being a bKash invoice.
 *
 * ## WHMCS 9 and invoice immutability
 *
 * WHMCS 9.0 declared non-Draft invoices immutable. In practice the enforcement
 * is at the application layer, not the database: an INSERT into
 * tblinvoiceitems still succeeds and still renders, but updateInvoiceTotal()
 * no longer recalculates, leaving an invoice whose items do not add up to its
 * own total.
 *
 * Rather than give up, this class writes the totals itself and then *verifies*
 * the write. Three outcomes:
 *
 *   1. updateInvoiceTotal() did the job (WHMCS 8.x)     → nothing more to do
 *   2. it did not, but our direct write stuck (WHMCS 9) → line item works
 *   3. neither stuck                                    → line items are
 *      impossible here; the item is removed, the fact is remembered, and
 *      PaymentService charges a disclosed surcharge instead
 *
 * Case 3 is the safety net, not the plan. Because it is decided by measuring
 * rather than by version sniffing, it keeps working when WHMCS changes again.
 *
 * Note the other routes were considered and rejected: the UpdateInvoice API
 * refuses to add items to a published invoice on 9.x;
 * $allow_adminarea_invoice_mutation is admin-area only and slated for removal;
 * and flipping an invoice to Draft and republishing risks reassigning its
 * invoice number and re-firing creation hooks.
 */
final class FeeService
{
    /** Marker in tblinvoiceitems.type used to find our own line again. */
    public const ITEM_TYPE = 'dctitbkash_fee';

    /** MetaStore key recording whether invoice mutation actually works here. */
    private const CAPABILITY_KEY = 'invoice_mutation';

    /** Guards against updateInvoiceTotal() re-entering us via its own hook. */
    private static bool $syncing = false;

    public function __construct(
        private readonly Settings $settings,
        private readonly Logger $logger,
        private readonly KeyValueStore $meta,
    ) {
    }

    /**
     * Whether the fee can be an invoice line item on this installation.
     *
     * Optimistic: assumed possible until a write is proven not to stick.
     */
    public function usesLineItem(): bool
    {
        $capability = $this->meta->get(self::CAPABILITY_KEY);

        return !is_array($capability) || ($capability['ok'] ?? true) !== false;
    }

    /**
     * The amount to add on top of the invoice balance at the gateway.
     *
     * Zero whenever the fee is (or will be) a line item — otherwise the
     * customer pays it twice. Lives here rather than on PaymentService so the
     * pay button can render its disclosure without constructing an API client.
     */
    public function surchargeFor(float $balance): float
    {
        return $this->usesLineItem() ? 0.0 : $this->feeFor($balance);
    }

    /**
     * Bring the fee line into agreement with the invoice's current gateway.
     *
     * @param string|null $gateway Gateway being switched to. Null reads the
     *                             invoice's stored paymentmethod — pass it
     *                             explicitly from InvoiceChangeGateway, where
     *                             the database has not been updated yet.
     *
     * @return bool Whether anything changed.
     */
    public function sync(int $invoiceId, ?string $gateway = null): bool
    {
        if (self::$syncing || $invoiceId <= 0) {
            return false;
        }

        self::$syncing = true;

        try {
            return $this->doSync($invoiceId, $gateway);
        } catch (Throwable $e) {
            // Never let fee bookkeeping break invoice display or payment.
            $this->logger->event('Fee sync failed', [
                'invoice_id' => $invoiceId,
                'error'      => $e->getMessage(),
            ]);

            return false;
        } finally {
            self::$syncing = false;
        }
    }

    private function doSync(int $invoiceId, ?string $gateway): bool
    {
        $invoice = Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->first(['id', 'userid', 'status', 'paymentmethod', 'duedate']);

        if ($invoice === null) {
            return false;
        }

        // Only ever touch an invoice that is still fully outstanding. Editing
        // the total of a paid — or part-paid — invoice corrupts the balance.
        if ($invoice->status !== 'Unpaid' || $this->hasPayments($invoiceId)) {
            return false;
        }

        $existing = $this->existingFee($invoiceId);
        $previous = $existing !== null ? (float) $existing->amount : 0.0;

        $gateway = $gateway ?? (string) $invoice->paymentmethod;

        $wanted = $gateway === Settings::GATEWAY
            && $this->settings->feeEnabled()
            && $this->usesLineItem()
                ? $this->calculate($invoiceId)
                : 0.0;

        if ($wanted <= 0.0) {
            if ($existing === null) {
                return false;
            }

            $this->deleteItem($invoiceId);
            $this->applyTotals($invoiceId, -$previous);

            $this->logger->event('Fee line removed', [
                'invoice_id' => $invoiceId,
                'gateway'    => $gateway,
            ]);

            return true;
        }

        // Already correct to the paisa — leave it alone so we do not churn
        // updateInvoiceTotal on every page view.
        if ($existing !== null && $this->sameAmount($previous, $wanted)) {
            return false;
        }

        if ($existing !== null) {
            Capsule::table('tblinvoiceitems')
                ->where('id', $existing->id)
                ->update([
                    'amount'      => $this->money($wanted),
                    'description' => $this->settings->feeDescription(),
                ]);
        } else {
            Capsule::table('tblinvoiceitems')->insert([
                'invoiceid'     => $invoiceId,
                'userid'        => (int) $invoice->userid,
                'type'          => self::ITEM_TYPE,
                'relid'         => 0,
                'description'   => $this->settings->feeDescription(),
                'amount'        => $this->money($wanted),
                'taxed'         => $this->settings->feeIsTaxed() ? 1 : 0,
                'duedate'       => $invoice->duedate,
                'paymentmethod' => '',
                'notes'         => '',
            ]);
        }

        if (!$this->applyTotals($invoiceId, $wanted - $previous)) {
            // The invoice total refused to move. Leaving the item would show
            // the customer a line the invoice does not actually charge for.
            $this->deleteItem($invoiceId);
            $this->disableLineItems($invoiceId);

            return true;
        }

        $this->logger->event('Fee line applied', [
            'invoice_id' => $invoiceId,
            'amount'     => $wanted,
            'mode'       => $this->settings->feeMode(),
        ]);

        return true;
    }

    /** Drop the fee line unconditionally and correct the totals. */
    public function remove(int $invoiceId): void
    {
        $existing = $this->existingFee($invoiceId);

        if ($existing === null) {
            return;
        }

        $this->deleteItem($invoiceId);
        $this->applyTotals($invoiceId, -(float) $existing->amount);
    }

    /**
     * Move the invoice totals by $delta, by whatever means works.
     *
     * @return bool Whether the invoice total actually ended up correct.
     */
    private function applyTotals(int $invoiceId, float $delta): bool
    {
        if ($this->sameAmount($delta, 0.0)) {
            return true;
        }

        $before   = $this->currentTotal($invoiceId);
        $expected = round($before + $delta + $this->taxOn($invoiceId, $delta), 2);

        // Preferred path: let WHMCS do it, so anything else it derives stays
        // consistent. This is a no-op on immutable invoices.
        if (function_exists('updateInvoiceTotal')) {
            updateInvoiceTotal($invoiceId);
        }

        if ($this->sameAmount($this->currentTotal($invoiceId), $expected)) {
            return true;
        }

        // WHMCS declined. Write the totals ourselves.
        $this->writeTotals($invoiceId, $delta);

        if ($this->sameAmount($this->currentTotal($invoiceId), $expected)) {
            return true;
        }

        $this->logger->event('Invoice total would not move', [
            'invoice_id'    => $invoiceId,
            'expected'      => $expected,
            'actual'        => $this->currentTotal($invoiceId),
            'whmcs_version' => Whmcs::version(),
        ]);

        return false;
    }

    /**
     * Adjust tblinvoices by a delta rather than recomputing from scratch.
     *
     * A delta is exact for a single added or removed line and avoids having to
     * reimplement WHMCS's tax handling (compound rates, per-item taxable
     * flags, credit application) — which is where a from-scratch recalculation
     * would silently get invoices wrong.
     */
    private function writeTotals(int $invoiceId, float $delta): void
    {
        $invoice = Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->first(['subtotal', 'tax', 'tax2', 'total', 'taxrate', 'taxrate2']);

        if ($invoice === null) {
            return;
        }

        $taxDelta  = 0.0;
        $tax2Delta = 0.0;

        if ($this->settings->feeIsTaxed()) {
            $taxDelta  = round($delta * ((float) $invoice->taxrate) / 100, 2);
            $tax2Delta = round($delta * ((float) $invoice->taxrate2) / 100, 2);
        }

        Capsule::table('tblinvoices')->where('id', $invoiceId)->update([
            'subtotal' => $this->money((float) $invoice->subtotal + $delta),
            'tax'      => $this->money((float) $invoice->tax + $taxDelta),
            'tax2'     => $this->money((float) $invoice->tax2 + $tax2Delta),
            'total'    => $this->money((float) $invoice->total + $delta + $taxDelta + $tax2Delta),
        ]);
    }

    private function taxOn(int $invoiceId, float $delta): float
    {
        if (!$this->settings->feeIsTaxed()) {
            return 0.0;
        }

        $rates = Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->first(['taxrate', 'taxrate2']);

        if ($rates === null) {
            return 0.0;
        }

        return round($delta * ((float) $rates->taxrate) / 100, 2)
            + round($delta * ((float) $rates->taxrate2) / 100, 2);
    }

    /**
     * Record that line items are impossible here, so every later invoice goes
     * straight to surcharge mode without repeating the failed write.
     */
    private function disableLineItems(int $invoiceId): void
    {
        $this->meta->put(self::CAPABILITY_KEY, [
            'ok'            => false,
            'checked_at'    => time(),
            'whmcs_version' => Whmcs::version(),
        ]);

        $this->logger->transaction([
            'invoice_id'    => $invoiceId,
            'whmcs_version' => Whmcs::version(),
            'note'          => 'This WHMCS will not let the module change invoice totals, so the '
                . 'bKash fee is now charged as a disclosed surcharge at payment time instead of '
                . 'appearing as an invoice line item.',
        ], 'Notice');
    }

    /** Re-enable line items — used after an upgrade, or by the probe tool. */
    public function resetCapability(): void
    {
        $this->meta->forget(self::CAPABILITY_KEY);
    }

    /**
     * The fee for this invoice as it stands, in BDT.
     *
     * Base is every line except our own, so the calculation is stable no
     * matter how many times it runs.
     */
    public function calculate(int $invoiceId): float
    {
        $base = (float) Capsule::table('tblinvoiceitems')
            ->where('invoiceid', $invoiceId)
            ->where('type', '!=', self::ITEM_TYPE)
            ->sum('amount');

        return $this->feeFor($base);
    }

    /**
     * @param float $base Invoice total excluding any bKash fee.
     */
    public function feeFor(float $base): float
    {
        $percent = $this->settings->feePercent();

        if ($percent <= 0 || $base <= 0) {
            return 0.0;
        }

        $rate = $percent / 100;

        // grossup: solve  base + fee - (base + fee) * rate = base
        // so the merchant still nets `base` after bKash takes `rate`.
        $fee = $this->settings->feeMode() === 'simple'
            ? $base * $rate
            : ($base / (1 - $rate)) - $base;

        return round($fee, 2);
    }

    public function existingFee(int $invoiceId): ?object
    {
        return Capsule::table('tblinvoiceitems')
            ->where('invoiceid', $invoiceId)
            ->where('type', self::ITEM_TYPE)
            ->first(['id', 'amount']);
    }

    private function deleteItem(int $invoiceId): void
    {
        Capsule::table('tblinvoiceitems')
            ->where('invoiceid', $invoiceId)
            ->where('type', self::ITEM_TYPE)
            ->delete();
    }

    private function currentTotal(int $invoiceId): float
    {
        return (float) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('total');
    }

    /** True if any payment has already been applied to this invoice. */
    private function hasPayments(int $invoiceId): bool
    {
        return Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->exists();
    }

    private function sameAmount(float $a, float $b): bool
    {
        return abs($a - $b) < 0.005;
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
