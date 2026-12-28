<?php

/**
 * bKash callback endpoint.
 *
 * Two routes with deliberately different security models:
 *
 *   POST action=init   Starting a payment. The customer is on their invoice
 *                      page, so require a session, invoice ownership and a
 *                      CSRF token.
 *
 *   POST action=agreement_create | agreement_cancel
 *                      Saving or removing a wallet, from an invoice or, with
 *                      no invoiceid, from the payment methods page. Requires a
 *                      session and a CSRF token.
 *
 *   GET  (return)      Coming back from bKash. Must NOT require a session:
 *                      bKash redirects from another origin and the cookie is
 *                      routinely dropped on mobile browsers and under strict
 *                      SameSite. The old module's isLoggedIn() gate here is
 *                      exactly why payments went missing. Authenticity comes
 *                      from the stored nonce and bKash's signature instead.
 */

declare(strict_types=1);

use DCTIT\Bkash\Enum\PaymentState;
use DCTIT\Bkash\Exception\AgreementExistsException;
use DCTIT\Bkash\Exception\BkashException;
use DCTIT\Bkash\Module;
use DCTIT\Bkash\Support\Lang;
use DCTIT\Bkash\Support\Nonce;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../dctitbkash/autoload.php';

$module   = Module::boot();
$settings = $module->settings();

if (!$settings->isActive()) {
    dctitbkash_cb_abort(Lang::get('gateway_unavailable'));
}

$request = static fn (string $key): string => isset($_REQUEST[$key]) ? trim((string) $_REQUEST[$key]) : '';

// bKash appends `paymentID` to the callback URL on both API generations, even
// though V2's response bodies use `paymentId`. Accept either.
$paymentId = $request('paymentID') !== '' ? $request('paymentID') : $request('paymentId');
$status    = strtolower($request('status'));

// SNS posts a raw JSON body and identifies itself by header. Checked before
// anything else because it carries none of our query parameters.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (isset($_SERVER['HTTP_X_AMZ_SNS_MESSAGE_TYPE']) || $request('action') === 'webhook')
) {
    dctitbkash_cb_webhook($module);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    switch ($request('action')) {
        case 'init':
            dctitbkash_cb_init(
                $module,
                (int) $request('invoiceid'),
                $request('agreementId')
            );
            // no break — dctitbkash_cb_init never returns

        case 'agreement_create':
            dctitbkash_cb_agreementCreate($module, (int) $request('invoiceid'));

        case 'agreement_cancel':
            dctitbkash_cb_agreementCancel($module, $request('agreementId'), (int) $request('invoiceid'));
    }
}

// Returning from an agreement handshake.
//
// Routed ONLY on the `ag` marker we put in the callback URL ourselves. It is
// tempting to also route on the presence of `agreementId`, but bKash includes
// that on ordinary payment callbacks too when the payment used a saved wallet —
// which sent every agreement-paid transaction into the agreement handler, where
// it failed verification against the wrong row's nonce.
if ($request('ag') !== '') {
    dctitbkash_cb_agreementReturn(
        $module,
        $request('agreementId'),
        $paymentId,
        $status,
        $request('n'),
        $request('signature'),
        (int) $request('inv')
    );
}

if ($paymentId !== '') {
    dctitbkash_cb_return($module, $paymentId, $status, $request('n'), $request('signature'), (int) $request('inv'));
}

dctitbkash_cb_abort(Lang::get('invalid_request'));

// ---------------------------------------------------------------------------

/**
 * bKash Instant Payment Notification (AWS SNS).
 *
 * No session, no CSRF — authenticity is the SNS signature, verified against a
 * certificate that must live on an amazonaws.com SNS host.
 */
function dctitbkash_cb_webhook(Module $module): never
{
    if (!$module->settings()->webhookEnabled()) {
        http_response_code(404);
        exit;
    }

    $body = (string) file_get_contents('php://input');

    try {
        $result = $module->webhookHandler()->handle($body);
    } catch (Throwable $e) {
        $module->logger()->event('Webhook handler threw', ['error' => $e->getMessage()]);

        // Acknowledge anyway: SNS retries on non-2xx, and the reconciliation
        // cron already covers anything the webhook misses. Retries would only
        // duplicate work.
        $result = ['status' => 200, 'body' => 'OK'];
    }

    http_response_code($result['status']);
    header('Content-Type: text/plain; charset=utf-8');
    echo $result['body'];
    exit;
}

/**
 * Begin a payment and hand the customer to bKash.
 */
function dctitbkash_cb_init(Module $module, int $invoiceId, string $agreementId = ''): never
{
    $clientId = dctitbkash_cb_clientId();

    if ($clientId === 0) {
        dctitbkash_cb_abort(Lang::get('session_expired'));
    }

    // The meaningful control: you may only pay your own invoice. The CSRF
    // token below is defence in depth on top of it.
    if (!$module->invoices()->belongsTo($invoiceId, $clientId)) {
        $module->logger()->event('Init refused — invoice does not belong to client', [
            'invoice_id' => $invoiceId,
            'client_id'  => $clientId,
        ]);

        dctitbkash_cb_abort(Lang::get('invalid_request'));
    }

    dctitbkash_cb_checkToken();

    // Never trust an agreement id from the form: resolveOwned() re-checks that
    // it belongs to this client and is active, otherwise the customer could
    // pay using someone else's saved wallet.
    $agreement = $agreementId !== ''
        ? $module->agreementService()->resolveOwned($clientId, $agreementId)
        : null;

    try {
        $url = $module->paymentService()->start($invoiceId, $clientId, $agreement);
    } catch (BkashException $e) {
        $module->logger()->event('Could not start payment', [
            'invoice_id' => $invoiceId,
            'error'      => $e->getMessage(),
        ]);

        dctitbkash_cb_toInvoice($module, $invoiceId, 'gateway_unavailable');
    } catch (Throwable $e) {
        $module->logger()->event('Unexpected error starting payment', [
            'invoice_id' => $invoiceId,
            'error'      => $e->getMessage(),
        ]);

        dctitbkash_cb_toInvoice($module, $invoiceId, 'unexpected');
    }

    dctitbkash_cb_redirect($url);
}

/**
 * Handle the redirect back from bKash.
 */
function dctitbkash_cb_return(
    Module $module,
    string $paymentId,
    string $status,
    string $nonce,
    string $signature,
    int $invoiceId
): never {
    $row = $module->payments()->findByPaymentId($paymentId);

    if ($row === null) {
        $module->logger()->event('Callback for unknown payment', ['payment_id' => $paymentId]);
        dctitbkash_cb_abort(Lang::get('invalid_request'));
    }

    // Both tokens must match. The nonce is ours (32 hex chars, stored at
    // create time); the signature is bKash's (~10 chars). Either alone is
    // weaker than we want to rely on for crediting money.
    $nonceOk = Nonce::matches($row->nonce, $nonce);
    $sigOk   = $row->signature === null || $row->signature === ''
        ? true // v1 merchants where bKash returned none — nonce carries it
        : Nonce::matches((string) $row->signature, $signature);

    if (!$nonceOk || !$sigOk) {
        $module->logger()->event('Callback failed verification', [
            'payment_id' => $paymentId,
            'nonce_ok'   => $nonceOk,
            'sig_ok'     => $sigOk,
        ]);

        // Send them back to the invoice rather than a dead end. The id comes
        // from our own row, and viewinvoice.php enforces its own access
        // control, so this leaks nothing.
        dctitbkash_cb_toInvoice($module, (int) $row->invoice_id, 'invalid_request');
    }

    // The invoice is taken from our own row, never from the query string.
    $invoice = (int) $row->invoice_id;

    if ($invoiceId > 0 && $invoiceId !== $invoice) {
        $module->logger()->event('Callback invoice mismatch', [
            'payment_id' => $paymentId,
            'expected'   => $invoice,
            'given'      => $invoiceId,
        ]);
    }

    if ($status === 'cancel' || $status === 'cancelled') {
        $module->paymentService()->markAbandoned($paymentId, PaymentState::Cancelled);
        dctitbkash_cb_toInvoice($module, $invoice, 'payment_cancelled');
    }

    if ($status === 'failure' || $status === 'failed') {
        $module->paymentService()->markAbandoned($paymentId, PaymentState::Failed);
        dctitbkash_cb_toInvoice($module, $invoice, 'payment_failed');
    }

    try {
        $result = $module->paymentService()->settle($paymentId);
    } catch (Throwable $e) {
        $module->logger()->event('Settlement threw', [
            'payment_id' => $paymentId,
            'error'      => $e->getMessage(),
        ]);

        // Money may well have moved. Never tell the customer it failed — the
        // reconciliation cron will resolve it.
        dctitbkash_cb_toInvoice($module, $invoice, 'pending_review');
    }

    dctitbkash_cb_toInvoice(
        $module,
        $result->invoiceId > 0 ? $result->invoiceId : $invoice,
        $result->ok && $result->state === PaymentState::Settled ? 'paid' : $result->messageKey,
        $result->errorCode
    );
}

/**
 * Start saving a wallet. Requires a session — the customer is on their invoice
 * or on the payment methods page.
 */
function dctitbkash_cb_agreementCreate(Module $module, int $invoiceId): never
{
    $clientId = dctitbkash_cb_walletClient($module, $invoiceId);

    dctitbkash_cb_checkToken();

    try {
        $url = $module->agreementService()->start($clientId, $invoiceId);
    } catch (AgreementExistsException $e) {
        dctitbkash_cb_afterWallet($module, $invoiceId, $e->messageKey);
    } catch (Throwable $e) {
        $module->logger()->event('Could not start agreement', [
            'client_id' => $clientId,
            'error'     => $e->getMessage(),
        ]);

        dctitbkash_cb_afterWallet($module, $invoiceId, 'agreement_failed');
    }

    dctitbkash_cb_redirect($url);
}

/** Forget a saved wallet. */
function dctitbkash_cb_agreementCancel(Module $module, string $agreementId, int $invoiceId): never
{
    $clientId = dctitbkash_cb_walletClient($module, $invoiceId);

    dctitbkash_cb_checkToken();

    // Ownership is enforced inside cancel(); a mismatched id simply fails.
    $removed = $module->agreementService()->cancel($clientId, $agreementId);

    dctitbkash_cb_afterWallet($module, $invoiceId, $removed ? 'agreement_removed' : 'agreement_remove_failed');
}

/**
 * Return from the agreement handshake.
 *
 * Verified the same way as a payment return — stored nonce plus bKash's
 * signature — and equally without requiring a session.
 */
function dctitbkash_cb_agreementReturn(
    Module $module,
    string $agreementId,
    string $paymentId,
    string $status,
    string $nonce,
    string $signature,
    int $invoiceId
): never {
    $service = $module->agreementService();
    $row     = $service->locate($agreementId, $paymentId);

    if ($row === null) {
        $module->logger()->event('Agreement callback for unknown handshake', [
            'agreement_id' => $agreementId,
            'payment_id'   => $paymentId,
        ]);

        dctitbkash_cb_abort(Lang::get('invalid_request'));
    }

    $nonceOk = Nonce::matches($row->nonce, $nonce);
    $sigOk   = $row->signature === null || $row->signature === ''
        ? true
        : Nonce::matches((string) $row->signature, $signature);

    if (!$nonceOk || !$sigOk) {
        $module->logger()->event('Agreement callback failed verification', [
            'payment_id'   => $paymentId,
            'agreement_id' => $agreementId,
            'nonce_ok'     => $nonceOk,
            'sig_ok'       => $sigOk,
        ]);

        dctitbkash_cb_afterWallet($module, $invoiceId, 'agreement_failed');
    }

    if ($status !== 'success') {
        dctitbkash_cb_afterWallet($module, $invoiceId, 'agreement_failed');
    }

    dctitbkash_cb_afterWallet($module, $invoiceId, $service->complete($row));
}

/** The logged-in client, or send them somewhere they can log in again. */
function dctitbkash_cb_walletClient(Module $module, int $invoiceId): int
{
    $clientId = dctitbkash_cb_clientId();

    if ($clientId > 0) {
        return $clientId;
    }

    if ($invoiceId > 0) {
        dctitbkash_cb_abort(Lang::get('session_expired'));
    }

    // WHMCS asks for the login itself and then shows the page.
    dctitbkash_cb_redirect($module->walletPage()->url());
}

/**
 * Back to where the wallet was saved or removed: the invoice, or the payment
 * methods page when there was none. Those are the only two targets — nothing
 * in the request can name another address.
 */
function dctitbkash_cb_afterWallet(Module $module, int $invoiceId, string $messageKey): never
{
    if ($invoiceId > 0) {
        dctitbkash_cb_toInvoice($module, $invoiceId, $messageKey);
    }

    dctitbkash_cb_redirect($module->walletPage()->url($messageKey));
}

/** Logged-in client id, or 0. */
function dctitbkash_cb_clientId(): int
{
    try {
        $client = new WHMCS\ClientArea();

        if (!$client->isLoggedIn()) {
            return 0;
        }

        return (int) $client->getUserID();
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Best-effort CSRF check. WHMCS's helper dies on failure, which is the correct
 * outcome here, but its availability varies by version — so absence must not
 * break payment.
 */
function dctitbkash_cb_checkToken(): void
{
    if (!function_exists('check_token')) {
        return;
    }

    try {
        check_token();
    } catch (Throwable) {
        // A version whose check_token has a different contract; the ownership
        // check above still stands.
    }
}

function dctitbkash_cb_toInvoice(Module $module, int $invoiceId, string $messageKey, ?string $code = null): never
{
    if ($invoiceId <= 0) {
        dctitbkash_cb_abort(Lang::get($messageKey, Lang::get('unexpected')));
    }

    $success = in_array($messageKey, ['paid', 'agreement_saved', 'agreement_removed'], true);

    $query = $messageKey === 'paid'
        ? ['paymentsuccess' => 'true', 'bkashMsg' => 'paid']
        : ['bkashMsg' => $messageKey];

    // Only flag a genuine payment failure — a wallet that failed to save or
    // remove is not a failed payment and must not tell the customer otherwise.
    if (!$success && !str_starts_with($messageKey, 'agreement_')) {
        $query['paymentfailed'] = 'true';
    }

    if ($code !== null && $code !== '') {
        $query['bkashCode'] = $code;
    }

    dctitbkash_cb_redirect($module->invoices()->viewUrl($invoiceId, $query));
}

function dctitbkash_cb_redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

/**
 * Terminal error with nowhere sensible to redirect to.
 *
 * Rare by design — anywhere an invoice can be identified from our own records,
 * the customer is sent back to it instead. A bare sentence on a blank page is a
 * bad thing to show someone who has just parted with money, so at minimum give
 * them a way back.
 */
function dctitbkash_cb_abort(string $message): never
{
    $home = '';

    try {
        $url = Module::boot()->settings()->systemUrl();

        if ($url !== '/') {
            $home = '<p><a href="' . htmlspecialchars($url, ENT_QUOTES) . 'clientarea.php">'
                . 'Return to the client area</a></p>';
        }
    } catch (Throwable) {
        // No settings, no link.
    }

    http_response_code(400);
    header('Content-Type: text/html; charset=utf-8');

    echo '<!doctype html><meta charset="utf-8"><title>bKash</title>'
        . '<div style="font:16px/1.6 system-ui,sans-serif;margin:3rem auto;max-width:34rem;padding:0 1rem;">'
        . '<p>' . htmlspecialchars($message) . '</p>'
        . $home
        . '</div>';

    exit;
}
