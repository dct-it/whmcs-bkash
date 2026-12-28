<?php

/**
 * bKash gateway hooks.
 *
 * WHMCS auto-discovers hooks.php inside a gateway's own directory, so this
 * ships with the module rather than needing a separate file dropped into
 * includes/hooks/. One less install step and one less thing to forget when
 * upgrading.
 *
 * Main responsibility: keep the convenience fee line item in step with the
 * invoice's selected payment gateway. The fee must appear when an
 * invoice is going to be paid by bKash and disappear the moment it is not —
 * otherwise a customer who switches to bank transfer still pays a bKash fee.
 */

declare(strict_types=1);

use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Invoice\FeeService;
use DCTIT\Bkash\Module;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/autoload.php';

/**
 * Fee sync, guarded so a broken gateway config can never take down invoicing.
 */
function dctitbkash_sync_fee(int $invoiceId, ?string $gateway = null): bool
{
    if ($invoiceId <= 0) {
        return false;
    }

    try {
        $module = Module::boot();

        if (!$module->settings()->isActive()) {
            return false;
        }

        return $module->fees()->sync($invoiceId, $gateway);
    } catch (Throwable $e) {
        // Invoicing must survive anything we get wrong here.
        if (function_exists('logActivity')) {
            logActivity('bKash fee sync error (invoice ' . $invoiceId . '): ' . $e->getMessage());
        }

        return false;
    }
}

/**
 * The customer or an admin picked a different gateway.
 *
 * $vars['paymentmethod'] is the gateway being switched *to*; the invoice row
 * has not been updated yet, so it must be passed through explicitly rather
 * than re-read from the database — reading it back gives the old gateway and
 * the fee would never be removed.
 */
add_hook('InvoiceChangeGateway', 1, static function (array $vars): void {
    dctitbkash_sync_fee(
        (int) ($vars['invoiceid'] ?? 0),
        isset($vars['paymentmethod']) ? (string) $vars['paymentmethod'] : null
    );
});

/**
 * A new invoice may already default to bKash — from the client's stored
 * payment method, or from the order it was raised against.
 */
add_hook('InvoiceCreated', 1, static function (array $vars): void {
    dctitbkash_sync_fee((int) ($vars['invoiceid'] ?? 0));
});

/**
 * Invoice totals changed — an admin edited a line, a credit was applied, a
 * product was added. Re-derive the fee so it stays proportional.
 *
 * FeeService guards against re-entry: our own updateInvoiceTotal() call fires
 * this same hook.
 */
add_hook('UpdateInvoiceTotal', 1, static function (array $vars): void {
    dctitbkash_sync_fee((int) ($vars['invoiceid'] ?? 0));
});

/**
 * Last line of defence before the customer is sent to bKash.
 *
 * If every hook above somehow missed, this catches it while the invoice is
 * being rendered, so the amount charged always matches what the invoice shows.
 */
add_hook('ClientAreaPageViewInvoice', 1, static function (array $vars): array {
    $invoiceId = (int) ($vars['invoiceid'] ?? ($_GET['id'] ?? 0));

    if ($invoiceId <= 0) {
        return [];
    }

    // sync() is a no-op unless something is actually wrong, so this normally
    // costs one indexed query.
    if (dctitbkash_sync_fee($invoiceId)) {
        // The page's invoice totals were assembled before this hook ran, so a
        // changed total would render stale. Re-request once rather than show
        // the customer a figure that differs from what we charge.
        try {
            $url = Module::boot()->settings()->systemUrl() . 'viewinvoice.php?id=' . $invoiceId;

            header('Location: ' . $url, true, 303);
            exit;
        } catch (Throwable) {
            // Fall through and render; the next view will be correct.
        }
    }

    return [];
});

/**
 * Expose the gateway slug and fee marker to templates that want to style or
 * annotate the fee line.
 */
add_hook('ClientAreaPageViewInvoice', 2, static fn (): array => [
    'dctitbkashGateway' => Settings::GATEWAY,
    'dctitbkashFeeType' => FeeService::ITEM_TYPE,
]);

/**
 * The saved wallet, for themes that show it on the payment methods page.
 *
 * Data only: a theme that does not use {$dctitbkashWallet} is unaffected. See
 * README for the template snippet.
 */
add_hook('ClientAreaPaymentMethods', 1, static function (): array {
    try {
        $client = (new \WHMCS\Authentication\CurrentUser())->client();
        $wallet = Module::boot()->walletPage()->variables(
            $client !== null ? (int) $client->id : 0,
            isset($_GET['bkashMsg']) ? (string) $_GET['bkashMsg'] : ''
        );

        if ($wallet !== null) {
            $wallet['token'] = function_exists('generate_token') ? generate_token('form') : '';
        }

        return ['dctitbkashWallet' => $wallet];
    } catch (Throwable $e) {
        // The page belongs to every gateway; never take it down.
        if (function_exists('logActivity')) {
            logActivity('bKash saved wallet error: ' . $e->getMessage());
        }

        return ['dctitbkashWallet' => null];
    }
});

/**
 * Reconciliation.
 *
 * bKash's tokenized product has no guaranteed server-to-server callback — the
 * browser redirect is the only notification, and webhooks are opt-in per
 * merchant. Without this, a customer who pays and then loses their connection
 * leaves the merchant paid and the invoice unpaid.
 *
 * AfterCronJob fires on every cron invocation, so on a WHMCS configured with
 * the recommended 5-minute system cron this runs often enough to be useful.
 */
add_hook('AfterCronJob', 1, static function (): void {
    try {
        $module = Module::boot();

        if (!$module->settings()->isActive() || !$module->settings()->reconciliationEnabled()) {
            return;
        }

        // Capped per run so a large backlog cannot stall the WHMCS cron; the
        // next invocation picks up where this one stopped.
        $module->reconciler()->run(25);
    } catch (Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('bKash reconciliation error: ' . $e->getMessage());
        }
    }
});
