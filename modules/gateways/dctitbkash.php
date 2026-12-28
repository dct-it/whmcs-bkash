<?php

/**
 * bKash Tokenized Checkout for WHMCS.
 *
 * WHMCS entry points only — every one of these delegates immediately. Keeping
 * this file thin is what lets the rest of the module be tested without WHMCS.
 *
 * @see modules/gateways/dctitbkash/ for the implementation
 */

declare(strict_types=1);

use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Exception\ApiException;
use DCTIT\Bkash\Exception\BkashException;
use DCTIT\Bkash\Exception\TokenException;
use DCTIT\Bkash\Module;
use DCTIT\Bkash\Storage\Migrator;
use DCTIT\Bkash\Support\Lang;
use DCTIT\Bkash\Support\PayerReference;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/dctitbkash/autoload.php';

function dctitbkash_MetaData(): array
{
    return [
        'DisplayName'                 => 'bKash',
        'APIVersion'                  => '1.1',
        'DisableLocalCreditCardInput' => true,
        // bKash agreements still require a PIN for every payment, so WHMCS
        // must not believe it can charge unattended. See README.
        'TokenisedStorage'            => false,
    ];
}

function dctitbkash_config(): array
{
    // The settings page is the one place guaranteed to be visited by an admin,
    // so it is where schema installation belongs — not on every page load.
    $status = dctitbkash_install();

    return [
        'FriendlyName' => [
            'Type'  => 'System',
            'Value' => 'bKash',
        ],
        // The status panel hangs off a real field's Description. A dedicated
        // 'System' row was tried first and rendered nothing: System fields use
        // Value rather than Description, and WHMCS only reliably renders one
        // for FriendlyName. Descriptions render on every field, every version.
        'sandbox' => [
            'FriendlyName' => 'Sandbox Mode',
            'Type'         => 'yesno',
            'Description'  => 'Use bKash\'s test environment. Turn this off for live payments.'
                . '<div style="margin-top:.75rem;padding-top:.75rem;border-top:1px solid #ddd;">'
                . $status . '</div>',
        ],
        'appKey' => [
            'FriendlyName' => 'App Key',
            'Type'         => 'text',
            'Size'         => '45',
            'Description'  => 'From your bKash merchant onboarding pack. In sandbox mode, leave all '
                . 'four credential fields blank to use bKash&rsquo;s public test credentials.',
        ],
        'appSecret' => [
            'FriendlyName' => 'App Secret',
            'Type'         => 'password',
            'Size'         => '60',
        ],
        'username' => [
            'FriendlyName' => 'Username',
            'Type'         => 'text',
            'Size'         => '30',
            'Description'  => 'Your bKash <em>API</em> username — not your merchant portal login.',
        ],
        'password' => [
            'FriendlyName' => 'Password',
            'Type'         => 'password',
            'Size'         => '30',
        ],
        'feePercent' => [
            'FriendlyName' => 'Convenience Fee %',
            'Type'         => 'text',
            'Size'         => '6',
            'Default'      => '0',
            'Description'  => 'Leave at 0 to disable. On WHMCS 8.x this is added to the invoice as a '
                . 'visible line item and removed automatically if the customer switches gateway. '
                . 'On WHMCS 9.0+ invoices are immutable, so it is instead disclosed on the payment '
                . 'button and added to the amount charged at bKash — the invoice total is unchanged.',
        ],

        // ------------------------------------------------------- advanced

        'feeMode' => [
            'FriendlyName' => 'Fee Calculation',
            'Type'         => 'dropdown',
            'Options'      => [
                'grossup' => 'Gross-up — you net the full invoice total after bKash takes its cut',
                'simple'  => 'Simple — a flat percentage surcharge',
            ],
            'Default'      => 'grossup',
        ],
        'feeDescription' => [
            'FriendlyName' => 'Fee Line Description',
            'Type'         => 'text',
            'Size'         => '40',
            'Default'      => 'bKash convenience fee',
            'Description'  => 'How the fee appears on the invoice.',
        ],
        'feeTaxed' => [
            'FriendlyName' => 'Fee is Taxable',
            'Type'         => 'yesno',
            'Description'  => 'Apply invoice tax to the convenience fee line.',
        ],
        'apiVersion' => [
            'FriendlyName' => 'API Version',
            'Type'         => 'dropdown',
            'Options'      => [
                'auto'         => 'Auto-detect (recommended)',
                'v2'           => 'V2',
                'v1.2.0-beta'  => 'v1.2.0-beta (legacy)',
            ],
            'Default'      => 'auto',
            'Description'  => 'bKash enables V2 per merchant. Leave on auto-detect unless told otherwise.',
        ],
        'intent' => [
            'FriendlyName' => 'Payment Intent',
            'Type'         => 'dropdown',
            'Options'      => [
                'sale'          => 'Sale — capture immediately',
                'authorization' => 'Authorization — capture later',
            ],
            'Default'      => 'sale',
            'Description'  => 'Authorization requires bKash to enable it for your merchant account. '
                . 'Invoices stay unpaid until you capture.',
        ],
        'abandonAfter' => [
            'FriendlyName' => 'Give Up After (hours)',
            'Type'         => 'text',
            'Size'         => '6',
            'Default'      => '2',
            'Description'  => 'How long the cron keeps trying to complete an unfinished payment '
                . 'before writing it off. bKash authorisations are short-lived, so retrying for '
                . 'days is thousands of pointless API calls. Payments bKash has already completed '
                . 'are chased far longer and never written off automatically.',
        ],
        'reconcileAfter' => [
            'FriendlyName' => 'Reconcile After (minutes)',
            'Type'         => 'text',
            'Size'         => '6',
            'Default'      => '15',
            'Description'  => 'How long a started payment must go unresolved before the cron asks '
                . 'bKash what happened to it. This is what recovers payments where the customer '
                . 'never made it back to your site. Lower it to 1 while testing.',
        ],
        'debugLogging' => [
            'FriendlyName' => 'Debug Logging',
            'Type'         => 'yesno',
            'Description'  => 'Log every bKash API call to Utilities &rsaquo; Logs &rsaquo; Module Log. '
                . 'Credentials are always redacted.',
        ],
    ];
}

/**
 * Install/upgrade the schema and build the status panel shown on the settings
 * page. Never throws — a broken connection must not make the page unreachable.
 */
function dctitbkash_install(): string
{
    $lines = [];

    try {
        $module   = Module::boot();
        $migrator = $module->migrator();

        if ($migrator->needsMigration()) {
            $errors = $migrator->migrate();

            $lines[] = $errors === []
                ? dctitbkash_badge('success', 'Database tables installed (schema v' . Migrator::SCHEMA_VERSION . ')')
                : dctitbkash_badge('danger', 'Schema install failed: ' . htmlspecialchars(implode('; ', $errors)));
        } else {
            $lines[] = dctitbkash_badge('success', 'Schema v' . $migrator->currentVersion());
        }

        $settings = $module->settings();

        if ($settings->usingSandboxDefaults()) {
            $lines[] = dctitbkash_badge(
                'info',
                'Using bKash&rsquo;s public sandbox credentials — leave the four fields below blank '
                . 'to keep them, or enter your own.'
            );
        }

        if ($settings->credentials()->isComplete()) {
            $lines[] = dctitbkash_detectVersion($module);
        } else {
            $lines[] = dctitbkash_badge('info', 'Enter your credentials to verify the connection.');
        }

        $lines[] = '<br><strong>Callback URL</strong> (bKash needs this whitelisted for your '
            . 'merchant account):<br><code>'
            . htmlspecialchars($settings->callbackUrl())
            . '</code>';

        // Same endpoint — SNS identifies itself by header. Surfaced separately
        // because merchants have to send it to bKash support by hand.
        $lines[] = '<br><strong>Webhook listener URL</strong> — optional. Send this to bKash '
            . 'support if you want Instant Payment Notifications; they enable it per merchant. '
            . 'Payments settle correctly without it.<br><code>'
            . htmlspecialchars($settings->callbackUrl())
            . '</code>';
    } catch (Throwable $e) {
        $lines[] = dctitbkash_badge('danger', htmlspecialchars($e->getMessage()));
    }

    return implode('<br>', $lines);
}

function dctitbkash_detectVersion(Module $module): string
{
    try {
        $version = $module->versionDetector()->detect();
        $env     = $module->settings()->environment()->value;

        return dctitbkash_badge(
            'success',
            sprintf('Connected to bKash %s (%s)', $version->label(), $env)
        );
    } catch (TokenException $e) {
        // bKash reports bad credentials as HTTP 200 + statusCode 9999, so this
        // message matters — without it an admin sees "System error".
        return dctitbkash_badge('danger', 'bKash rejected these credentials: ' . htmlspecialchars($e->getMessage()));
    } catch (Throwable $e) {
        return dctitbkash_badge('warning', 'Could not reach bKash: ' . htmlspecialchars($e->getMessage()));
    }
}

function dctitbkash_badge(string $type, string $text): string
{
    $colours = [
        'success' => '#3c763d',
        'info'    => '#31708f',
        'warning' => '#8a6d3b',
        'danger'  => '#a94442',
    ];

    return sprintf(
        '<span style="color:%s;font-weight:600;">%s</span>',
        $colours[$type] ?? '#333',
        $text
    );
}

/**
 * The pay button on the invoice.
 *
 * Posts to the callback rather than creating a bKash payment here — otherwise
 * every invoice page view would open a payment at bKash.
 */
function dctitbkash_link(array $params): string
{
    $invoiceId = (int) ($params['invoiceid'] ?? 0);
    $clientId  = (int) ($params['clientdetails']['userid'] ?? $params['userid'] ?? 0);

    $action = rtrim((string) ($params['systemurl'] ?? ''), '/')
        . '/modules/gateways/callback/dctitbkash.php';
    $action = htmlspecialchars($action, ENT_QUOTES);

    $label = htmlspecialchars(Lang::get('pay_button', 'Pay with bKash'), ENT_QUOTES);
    $token = function_exists('generate_token') ? generate_token('form') : '';

    $surcharge = dctitbkash_surchargeNotice((float) ($params['amount'] ?? 0));
    $saved     = dctitbkash_savedWallets($clientId);

    // Chooser goes inside the pay form; wallet management goes after it.
    // Forms cannot nest — a nested one is dropped by every browser, which
    // would silently break the buttons.
    $chooser = dctitbkash_walletChooser($saved);
    $manage  = dctitbkash_walletActions($saved, $invoiceId, $action, $token);
    $notice  = dctitbkash_notice();

    return <<<HTML
        <form method="post" action="{$action}" class="dctitbkash-form">
            {$token}
            <input type="hidden" name="action" value="init">
            <input type="hidden" name="invoiceid" value="{$invoiceId}">
            {$surcharge}
            {$chooser}
            <button type="submit" class="btn btn-primary dctitbkash-pay">{$label}</button>
        </form>
        {$manage}
        {$notice}
        HTML;
}

/**
 * Disclose the surcharge when it is not on the invoice.
 *
 * On WHMCS 9.0+ invoices are immutable, so the fee cannot be a line item and
 * the customer would otherwise be charged more than the invoice says with no
 * warning. Saying so here is not optional.
 */
function dctitbkash_surchargeNotice(float $balance): string
{
    if ($balance <= 0) {
        return '';
    }

    try {
        // fees() deliberately, not paymentService() — this runs on every
        // invoice page view and must not construct an API client.
        $fee = Module::boot()->fees()->surchargeFor($balance);
    } catch (Throwable) {
        return '';
    }

    if ($fee <= 0) {
        return '';
    }

    $message = htmlspecialchars(sprintf(
        Lang::get('surcharge_notice'),
        number_format($fee, 2),
        number_format($balance + $fee, 2)
    ));

    return '<div class="dctitbkash-surcharge" style="margin-bottom:.75rem;">' . $message . '</div>';
}

/**
 * @return array<int,object> Active saved wallets, or none if agreements are
 *                           off or unavailable — they must never block paying.
 */
function dctitbkash_savedWallets(int $clientId): array
{
    if ($clientId <= 0) {
        return [];
    }

    try {
        $service = Module::boot()->agreementService();

        return $service->enabled() ? $service->activeFor($clientId) : [];
    } catch (Throwable) {
        return [];
    }
}

/**
 * Radio list of saved wallets, rendered inside the pay form.
 *
 * Agreements surface where they are used rather than on a separate settings
 * page — the benefit only exists at the moment of paying.
 *
 * @param array<int,object> $saved
 */
function dctitbkash_walletChooser(array $saved): string
{
    if ($saved === []) {
        return '';
    }

    $heading = htmlspecialchars(Lang::get('saved_wallets'), ENT_QUOTES);
    $other   = htmlspecialchars(Lang::get('use_another_number'), ENT_QUOTES);

    $options = '';

    foreach ($saved as $index => $wallet) {
        $id     = htmlspecialchars((string) $wallet->agreement_id, ENT_QUOTES);
        $masked = htmlspecialchars(
            PayerReference::mask($wallet->customer_msisdn, $wallet->payer_reference),
            ENT_QUOTES
        );
        $checked = $index === 0 ? ' checked' : '';

        $options .= '<label style="display:block;margin:.25rem 0;">'
            . '<input type="radio" name="agreementId" value="' . $id . '"' . $checked . '> '
            . $masked . '</label>';
    }

    return <<<HTML
        <fieldset class="dctitbkash-wallets" style="margin-bottom:.75rem;border:0;padding:0;">
            <legend style="font-size:1rem;border:0;margin-bottom:.25rem;">{$heading}</legend>
            {$options}
            <label style="display:block;margin:.25rem 0;">
                <input type="radio" name="agreementId" value=""> {$other}
            </label>
        </fieldset>
        HTML;
}

/**
 * Add / remove wallet forms, rendered after the pay form.
 *
 * @param array<int,object> $saved
 */
function dctitbkash_walletActions(array $saved, int $invoiceId, string $action, string $token): string
{
    try {
        if (!Module::boot()->agreementService()->enabled()) {
            return '';
        }
    } catch (Throwable) {
        return '';
    }

    $html = '';

    foreach ($saved as $wallet) {
        $id     = htmlspecialchars((string) $wallet->agreement_id, ENT_QUOTES);
        $masked = htmlspecialchars(
            PayerReference::mask($wallet->customer_msisdn, $wallet->payer_reference),
            ENT_QUOTES
        );
        $remove = htmlspecialchars(Lang::get('remove_wallet'), ENT_QUOTES);

        $html .= <<<HTML
            <form method="post" action="{$action}" class="dctitbkash-agreement" style="display:inline;">
                {$token}
                <input type="hidden" name="action" value="agreement_cancel">
                <input type="hidden" name="invoiceid" value="{$invoiceId}">
                <input type="hidden" name="agreementId" value="{$id}">
                <button type="submit" class="btn btn-link btn-sm" style="padding:0 .4rem;">
                    {$remove} {$masked}
                </button>
            </form>
            HTML;
    }

    if ($saved === []) {
        $add = htmlspecialchars(Lang::get('save_wallet'), ENT_QUOTES);

        $html .= <<<HTML
            <form method="post" action="{$action}" class="dctitbkash-agreement">
                {$token}
                <input type="hidden" name="action" value="agreement_create">
                <input type="hidden" name="invoiceid" value="{$invoiceId}">
                <button type="submit" class="btn btn-link btn-sm" style="padding:0;">{$add}</button>
            </form>
            HTML;
    }

    return $html === '' ? '' : '<div class="dctitbkash-manage" style="margin-top:.5rem;">' . $html . '</div>';
}

/**
 * Render a message passed back through the redirect from the callback.
 */
function dctitbkash_notice(): string
{
    $key = isset($_GET['bkashMsg']) ? (string) $_GET['bkashMsg'] : '';

    if ($key === '' || !preg_match('/^[a-z_]{3,40}$/', $key)) {
        return '';
    }

    $code    = isset($_GET['bkashCode']) ? preg_replace('/[^0-9a-z_]/i', '', (string) $_GET['bkashCode']) : '';
    $message = Lang::get($key);

    if ($message === '') {
        return '';
    }

    if ($code !== '') {
        $detail = Lang::bkashCode($code);

        if ($detail !== '' && $detail !== $message) {
            $message .= ' (' . $detail . ')';
        }
    }

    $success = in_array($key, ['paid', 'agreement_saved', 'agreement_removed'], true);
    $style   = $success ? 'alert-success' : 'alert-danger';

    return sprintf(
        '<div class="alert %s" style="margin-top:12px;">%s</div>',
        $style,
        htmlspecialchars($message)
    );
}

function dctitbkash_refund(array $params): array
{
    try {
        return Module::boot()->refundService()->refund(
            (string) ($params['transid'] ?? ''),
            (float) ($params['amount'] ?? 0),
            (int) ($params['invoiceid'] ?? 0),
        );
    } catch (BkashException $e) {
        return ['status' => 'error', 'rawdata' => $e->getMessage()];
    } catch (Throwable $e) {
        return ['status' => 'error', 'rawdata' => $e->getMessage()];
    }
}

/**
 * Capture a previously authorised payment. Only reachable when intent is set
 * to authorization.
 */
function dctitbkash_capture(array $params): array
{
    $invoiceId = (int) ($params['invoiceid'] ?? 0);

    try {
        $module   = Module::boot();
        $payments = $module->payments();

        $pending = null;

        foreach ($payments->findForInvoice($invoiceId) as $row) {
            if ($row->state === \DCTIT\Bkash\Enum\PaymentState::Authorized->value) {
                $pending = $row;
                break;
            }
        }

        if ($pending === null) {
            return [
                'status'  => 'declined',
                'rawdata' => 'No authorised bKash payment found for this invoice.',
            ];
        }

        $result = $module->api()->capturePayment(
            (string) $pending->payment_id,
            !empty($pending->agreement_id)
        );

        if (!$result->isCompleted()) {
            return [
                'status'  => 'declined',
                'rawdata' => $result->raw,
            ];
        }

        // Route through the normal settlement path so the invoice credit,
        // duplicate protection and logging all behave identically.
        $settlement = $module->paymentService()->settle((string) $pending->payment_id, false);

        return [
            'status'  => $settlement->ok ? 'success' : 'declined',
            'transid' => $settlement->trxId ?? ($result->trxId ?? ''),
            'rawdata' => $result->raw,
            'fees'    => 0,
        ];
    } catch (ApiException $e) {
        return ['status' => 'declined', 'rawdata' => $e->error()->toArray()];
    } catch (Throwable $e) {
        return ['status' => 'error', 'rawdata' => $e->getMessage()];
    }
}

/**
 * Shown on the admin invoice page — a quick way to see what bKash thinks,
 * without digging through the module log.
 */
function dctitbkash_adminstatusmsg(array $params): ?array
{
    $invoiceId = (int) ($params['invoiceid'] ?? 0);

    if ($invoiceId <= 0) {
        return null;
    }

    try {
        $rows = Module::boot()->payments()->findForInvoice($invoiceId);
    } catch (Throwable) {
        return null;
    }

    if ($rows === []) {
        return null;
    }

    $latest  = $rows[0];
    $version = ApiVersion::tryFrom((string) $latest->api_version);

    $message = sprintf(
        'bKash payment <strong>%s</strong> — state: <strong>%s</strong>%s%s',
        htmlspecialchars((string) $latest->payment_id),
        htmlspecialchars((string) $latest->state),
        $latest->trx_id ? ', trxID: <strong>' . htmlspecialchars((string) $latest->trx_id) . '</strong>' : '',
        $version ? ' (' . $version->label() . ')' : ''
    );

    return [
        'type'    => $latest->state === 'settled' ? 'success' : 'info',
        'title'   => 'bKash',
        'message' => $message,
    ];
}
