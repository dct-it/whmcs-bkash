# bKash Tokenized Checkout for WHMCS

A modern bKash payment gateway module for WHMCS, supporting both live
generations of the bKash Tokenized Checkout API.

> **Status: feature-complete, in sandbox testing.** Payments, refunds, the fee
> line item and wallet management have been exercised on a live WHMCS 9 install
> against bKash's sandbox. Reconciliation and webhooks are not yet confirmed
> there. Test in sandbox before going live.

## Why another bKash module

Existing modules (including the one this replaces) share a set of problems that
cost real money:

- A fresh `token/grant` on **every** API call, which bKash rate-limits.
- `file_get_contents()` without `ignore_errors`, which throws away bKash's error
  bodies — so failures surface as "invalid response" with no detail.
- No fallback when `execute` times out, leaving payments that succeeded at bKash
  recorded nowhere.
- A login check on the callback, so a customer whose session cookie is dropped
  during the bKash redirect pays and the invoice stays unpaid.
- Rounding that charges less than the invoice while crediting it in full.

This module addresses each of those directly.

## Features

- **Both API generations.** V2 and v1.2.0-beta, auto-detected per merchant —
  bKash enables V2 per-MID, so the right one is chosen for you.
- **Redirect checkout.** No JavaScript SDK, no jQuery dependency, no theme
  coupling; works on every mobile browser.
- **Token caching** with refresh-token support and automatic re-grant on expiry.
- **Convenience fee as a visible invoice line item**, added and removed
  automatically as the customer changes payment method — including on WHMCS 9,
  where invoices are otherwise immutable.
- **Refunds** from the WHMCS admin area, including partial refunds and refund
  status polling.
- **Auth & capture** for merchants provisioned for `intent: authorization`.
- **Agreements** — customers who consent once pay with only their PIN afterwards.
- **Reconciliation** so payments completed at bKash are never lost, even if the
  customer closes their browser mid-redirect.
- **Webhook support** (bKash activates this per merchant on request) as an
  accelerator, never a dependency.
- **Bangla and English** customer-facing errors; V2 supplies Bangla directly.
- **Safe logging** — credentials are redacted by WHMCS before anything is stored.

## Requirements

- WHMCS 8.0 or newer
- PHP 8.1+
- cURL extension
- A bKash **Tokenized Checkout** merchant account (this module does not support
  the legacy Checkout product)
- Invoices settled in **BDT**

## Installation

1. Copy `modules/gateways/` into your WHMCS root, merging with the existing
   directory. Everything the module needs — including its hooks — lives inside
   `modules/gateways/dctitbkash/`, so there is nothing to drop into
   `includes/hooks/`.
2. In WHMCS go to **Configuration ▸ System Settings ▸ Payment Gateways**,
   activate **bKash**, and enter your credentials. Opening this page also
   installs the module's database tables.
3. Set **Sandbox** on and run a test payment before going live.

To uninstall, deactivate the gateway and delete
`modules/gateways/dctitbkash/` plus `modules/gateways/dctitbkash.php`. The
`mod_dctitbkash_*` tables are left in place so payment history survives.

## Configuration

Six fields cover normal use:

| Field | Notes |
|---|---|
| Sandbox | Use bKash's test environment |
| App Key | From your bKash merchant onboarding pack |
| App Secret | |
| Username | bKash API username, not your portal login |
| Password | |
| Convenience fee % | Optional; see below |

In **sandbox mode**, leave all four credential fields blank and the module uses
bKash's published public test credentials, so you can try it immediately. This
never applies in live mode — blank credentials there fail with a clear error
rather than quietly pointing at a test account.

Everything else — API version, whether agreements are available, reconciliation,
logging — is detected or enabled automatically. Advanced overrides are available
but should rarely be needed.

### The convenience fee

The fee is added to the invoice as a **real line item**. The customer sees it
before committing, it shows up in reporting as income, and the amount sent to
bKash is simply the invoice balance.

**It is removed automatically if the invoice stops being a bKash invoice** — a
customer who selects bKash, then pays by bank transfer instead, is not charged a
bKash fee. The line is only ever touched while an invoice is fully unpaid.

This works on WHMCS 9 as well, despite 9.0 making non-Draft invoices immutable:
the module writes the invoice totals itself and verifies the result. If a future
WHMCS genuinely blocks that, it removes the line and falls back to charging the
fee as a surcharge at bKash, disclosed on the payment button:

> A bKash convenience fee of 18.85 BDT applies. You will be charged 1,018.85 BDT.

You will see a notice in the gateway log if that fallback ever activates.

Two calculation modes are available (Advanced ▸ Fee calculation):

| Mode | 1.85% on a ৳1,000 invoice | Meaning |
|---|---|---|
| **Gross-up** (default) | ৳18.85 → charge ৳1,018.85 | After bKash takes 1.85% of the charged amount, you still net ৳1,000 |
| Simple | ৳18.50 → charge ৳1,018.50 | A flat 1.85% surcharge; you net ৳981.15 + ৳18.50 = ৳999.65 |

Gross-up is the default because the field exists to recover bKash's merchant
fee, and a plain percentage quietly under-recovers it.

### Saved wallet on the payment methods page (optional)

Customers can save and remove their bKash wallet on the invoice without any
theme change. To show it on WHMCS's payment methods page too, add this to
`account-paymentmethods.tpl` in your theme and style it as you like:

```smarty
{if $dctitbkashWallet}
    {if $dctitbkashWallet.message}
        <div class="alert alert-{if $dctitbkashWallet.isSuccess}success{else}danger{/if}">{$dctitbkashWallet.message|escape}</div>
    {/if}
    {foreach $dctitbkashWallet.wallets as $wallet}
        <form method="post" action="{$dctitbkashWallet.action|escape}">
            {$dctitbkashWallet.token nofilter}
            <input type="hidden" name="action" value="agreement_cancel">
            <input type="hidden" name="agreementId" value="{$wallet.agreementId|escape}">
            bKash {$wallet.number|escape}, saved on {$wallet.savedAt|date_format:"%e %b %Y"}
            <button type="submit">Remove</button>
        </form>
    {/foreach}
    {if $dctitbkashWallet.canSave}
        <form method="post" action="{$dctitbkashWallet.action|escape}">
            {$dctitbkashWallet.token nofilter}
            <input type="hidden" name="action" value="agreement_create">
            <button type="submit">Save my bKash number</button>
        </form>
    {/if}
{/if}
```

`$dctitbkashWallet` is empty when saving wallets is switched off. It does not
look at the customer's currency; if you also bill in other currencies, show it
only to BDT customers.

### Webhooks (optional)

bKash activates webhooks manually per merchant. If you want them, send bKash
support the listener URL shown on the gateway settings page. The module works
correctly without them.

## What this module cannot do

**Automatic recurring billing.** A bKash agreement lets a returning customer pay
with only their PIN — it does **not** authorise silent charges. Every payment
still needs customer action, so WHMCS cannot auto-bill a bKash renewal. Silent
auto-debit is a separate bKash product; if your merchant account has it, that
would need additional work.

## Development

Two check suites, neither needing a WHMCS installation:

```bash
php tools/unit-check.php      # offline: fee maths, language, SNS trust → 82 passed
php tools/sandbox-check.php   # live sandbox, both API generations      → 32 passed
```

`sandbox-check.php` exercises every adapter method against bKash's public
sandbox credentials.

If your PHP CLI has no CA bundle configured, download one to `tools/cacert.pem`:

```bash
php -d curl.cainfo="$PWD/tools/cacert.pem" tools/sandbox-check.php
```

### First-run checklist

Neither check suite touches WHMCS, so these are the things only a real install
can prove. Turn **Debug Logging** on first — every API call then appears in
Utilities ▸ Logs ▸ Module Log with credentials redacted.

**Setup**
1. Open the gateway settings page. It should report the schema version and
   `Connected to bKash V2 (sandbox)`. A credentials error appears here, not as
   a mystery failure later.
2. Confirm `mod_dctitbkash_meta`, `_payments` and `_agreements` exist.

**Fee line item**
3. Select bKash on an unpaid invoice → fee line appears **and the subtotal and
   total both rise to match**. On WHMCS 9 this is the part to watch: if the
   totals do not move, the module removes the line and logs a notice.
4. Switch to another gateway → **the fee line disappears and totals drop back**.
5. Have an admin add a line → the fee re-proportions.
6. Confirm the fee is never touched on a paid or part-paid invoice.
7. Pay it. The invoice should be marked paid in full with **no debit note** for
   an overpayment.

**Payment**
7. Pay an invoice end to end. Invoice marked paid, one entry in the gateway log,
   `state = settled` in `mod_dctitbkash_payments`.
8. Press back and re-submit the return URL → should say already paid, not error.
9. Cancel at bKash → invoice untouched, no fee weirdness, sensible message.
10. Tamper with `n=` or `signature=` in the return URL → refused.

**Reconciliation** — the important one
11. Set **Reconcile After** to `1` minute. Start a payment, complete it at
    bKash, then close the tab before the redirect. Wait a minute, run:

    ```bash
    php modules/gateways/dctitbkash/reconcile.php
    ```

    It should report `settled 1` and the invoice should be marked paid. Put the
    setting back to 15 afterwards.

**Refunds**
12. Full refund from the admin area, then a partial one, then attempt to
    over-refund (should be declined with the refundable amount named).

**Agreements**
13. Save a wallet, pay with it (PIN only), then remove it.
14. Save a wallet, change the phone number in the client's WHMCS profile, then
    pay with the saved wallet. It must still work with only the PIN.
15. Save and remove from the payment methods page. Both must return there with a
    message.

**Then repeat 7 and 12 in live mode with a small real amount.**

## Roadmap

- [x] bKash API layer — both generations, sandbox-verified
- [x] Storage and migrations
- [x] Convenience fee as an invoice line item
- [x] WHMCS gateway entry file and settings
- [x] Callback router, payment and invoice services
- [x] Refunds and capture from the admin area
- [x] Bangla / English language files
- [x] Reconciliation cron
- [x] Webhook (SNS) listener
- [x] Saved wallets (agreements)
- [ ] Live testing against a real WHMCS install — sandbox and live

## Known limits

- In a mass payment, the fee is added again on top of invoices that already have one.

## Licence

There is no open source licence yet. All rights reserved by DCT IT.
