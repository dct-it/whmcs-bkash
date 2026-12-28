<?php

/**
 * Offline unit checks for logic that does not need WHMCS or the network.
 *
 * Usage: php tools/unit-check.php
 */

declare(strict_types=1);

require __DIR__ . '/../modules/gateways/dctitbkash/autoload.php';
require __DIR__ . '/ArrayKeyValueStore.php';
require __DIR__ . '/FakeCapsule.php';
require __DIR__ . '/FakeBkashApi.php';

use DCTIT\Bkash\Agreement\AgreementService;
use DCTIT\Bkash\Agreement\WalletPage;
use DCTIT\Bkash\Api\ApiError;
use DCTIT\Bkash\Api\Dto\PaymentResult;
use DCTIT\Bkash\Api\Dto\TokenSet;
use DCTIT\Bkash\Api\Endpoints;
use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Enum\Environment;
use DCTIT\Bkash\Enum\PaymentState;
use DCTIT\Bkash\Exception\AgreementExistsException;
use DCTIT\Bkash\Invoice\FeeService;
use DCTIT\Bkash\Invoice\InvoiceService;
use DCTIT\Bkash\Payment\PaymentService;
use DCTIT\Bkash\Payment\SettlementResult;
use DCTIT\Bkash\Storage\AgreementRepository;
use DCTIT\Bkash\Storage\PaymentRepository;
use DCTIT\Bkash\Support\Lang;
use DCTIT\Bkash\Support\Logger;
use DCTIT\Bkash\Support\Nonce;
use DCTIT\Bkash\Support\PayerReference;
use DCTIT\Bkash\Support\Whmcs;
use DCTIT\Bkash\Tools\ArrayKeyValueStore;
use DCTIT\Bkash\Tools\FakeBkashApi;
use DCTIT\Bkash\Webhook\SnsMessage;
use DCTIT\Bkash\Webhook\SnsVerifier;
use WHMCS\Database\Capsule;

$passed = 0;
$failed = 0;

function it(string $name, callable $fn): void
{
    global $passed, $failed;

    try {
        $fn();
        $passed++;
        printf("  \033[32mPASS\033[0m  %s\n", $name);
    } catch (Throwable $e) {
        $failed++;
        printf("  \033[31mFAIL\033[0m  %s\n        %s\n", $name, $e->getMessage());
    }
}

function assertSame(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            '%sexpected %s, got %s',
            $what !== '' ? $what . ': ' : '',
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

function feeService(array $overrides = [], ?ArrayKeyValueStore $store = null): FeeService
{
    return new FeeService(
        new Settings($overrides + ['feePercent' => '1.85']),
        new Logger('dctitbkash', false),
        $store ?? new ArrayKeyValueStore()
    );
}

/** A store that reports invoice mutation as proven impossible. */
function immutableStore(): ArrayKeyValueStore
{
    $store = new ArrayKeyValueStore();
    $store->put('invoice_mutation', ['ok' => false, 'checked_at' => time()]);

    return $store;
}

echo "\n\033[1mFee calculation\033[0m\n";

it('gross-up recovers bKash\'s cut exactly', static function (): void {
    $fee = feeService()->feeFor(1000.00);

    // 1000 / (1 - 0.0185) = 1018.85...  → fee 18.85
    assertSame(18.85, $fee);

    // The point of gross-up: after bKash takes its percentage of the *charged*
    // amount, the merchant is left with the original invoice total.
    $charged = 1000.00 + $fee;
    $netted  = round($charged - ($charged * 0.0185), 2);

    if (abs($netted - 1000.00) > 0.01) {
        throw new RuntimeException("merchant nets $netted, expected 1000.00");
    }
});

it('simple mode is a plain surcharge', static function (): void {
    assertSame(18.50, feeService(['feeMode' => 'simple'])->feeFor(1000.00));
});

it('surcharge is zero while line items still work', static function (): void {
    // Default assumption: the fee goes on the invoice, so adding it again at
    // the gateway would charge the customer twice.
    assertSame(0.0, feeService()->surchargeFor(1000.00));
    assertSame(true, feeService()->usesLineItem());
});

it('surcharge applies once a line item write is proven to fail', static function (): void {
    $service = feeService([], immutableStore());

    assertSame(false, $service->usesLineItem());
    assertSame(18.85, $service->surchargeFor(1000.00));
});

it('a zero fee never produces a surcharge', static function (): void {
    assertSame(0.0, feeService(['feePercent' => '0'], immutableStore())->surchargeFor(1000.00));
});

it('capability can be reset after a WHMCS upgrade', static function (): void {
    $store   = immutableStore();
    $service = feeService([], $store);

    assertSame(false, $service->usesLineItem());
    $service->resetCapability();
    assertSame(true, $service->usesLineItem());
});

it('gross-up exceeds simple percentage', static function (): void {
    $grossup = feeService()->feeFor(1000.00);
    $simple  = feeService(['feeMode' => 'simple'])->feeFor(1000.00);

    if ($grossup <= $simple) {
        throw new RuntimeException('gross-up should recover more than a flat percentage');
    }
});

it('zero percent disables the fee', static function (): void {
    assertSame(0.0, feeService(['feePercent' => '0'])->feeFor(1000.00));
});

it('negative and absurd percentages are ignored', static function (): void {
    assertSame(0.0, feeService(['feePercent' => '-5'])->feeFor(1000.00));
    assertSame(0.0, feeService(['feePercent' => '100'])->feeFor(1000.00));
    assertSame(0.0, feeService(['feePercent' => '150'])->feeFor(1000.00));
});

it('zero and negative bases yield no fee', static function (): void {
    assertSame(0.0, feeService()->feeFor(0.0));
    assertSame(0.0, feeService()->feeFor(-50.0));
});

it('fee is rounded to two decimals', static function (): void {
    $fee = feeService()->feeFor(333.33);

    assertSame($fee, round($fee, 2));
});

echo "\n\033[1mSettings defaults\033[0m\n";

it('fee mode defaults to gross-up', static function (): void {
    assertSame('grossup', (new Settings([]))->feeMode());
});

it('unknown fee mode falls back to gross-up', static function (): void {
    assertSame('grossup', (new Settings(['feeMode' => 'nonsense']))->feeMode());
});

it('optional features default to on', static function (): void {
    $s = new Settings([]);

    assertSame(true, $s->agreementsEnabled());
    assertSame(true, $s->reconciliationEnabled());
    assertSame(true, $s->webhookEnabled());
});

it('api version defaults to auto-detect', static function (): void {
    assertSame(null, (new Settings([]))->apiVersion());
    assertSame(ApiVersion::V2, (new Settings(['apiVersion' => 'v2']))->apiVersion());
});

it('sandbox with blank fields falls back to public test credentials', static function (): void {
    $settings = new Settings(['sandbox' => 'on']);

    assertSame(true, $settings->usingSandboxDefaults());
    assertSame('sandboxTokenizedUser02', $settings->credentials()->username);
    assertSame(true, $settings->credentials()->isComplete());
});

it('live mode never falls back', static function (): void {
    // Blank credentials in live mode must fail loudly, not quietly point at a
    // test account where payments would appear to work but collect nothing.
    $settings = new Settings([]);

    assertSame(false, $settings->usingSandboxDefaults());
    assertSame(false, $settings->credentials()->isComplete());
});

it('entered sandbox credentials win over the defaults', static function (): void {
    $settings = new Settings([
        'sandbox'   => 'on',
        'appKey'    => 'mine',
        'appSecret' => 'mine',
        'username'  => 'mine',
        'password'  => 'mine',
    ]);

    assertSame(false, $settings->usingSandboxDefaults());
    assertSame('mine', $settings->credentials()->username);
});

it('partially filled sandbox credentials are never mixed with defaults', static function (): void {
    // Blending a merchant's app key with bKash's username would fail in a way
    // nobody could diagnose.
    $settings = new Settings(['sandbox' => 'on', 'appKey' => 'mine']);

    assertSame(false, $settings->usingSandboxDefaults());
    assertSame('mine', $settings->credentials()->appKey);
    assertSame('', $settings->credentials()->username);
});

it('reconcile delay defaults to 15 minutes with a 1 minute floor', static function (): void {
    assertSame(15, (new Settings([]))->reconcileAfterMinutes());
    assertSame(1, (new Settings(['reconcileAfter' => '0']))->reconcileAfterMinutes());
    assertSame(1, (new Settings(['reconcileAfter' => '-5']))->reconcileAfterMinutes());
    assertSame(30, (new Settings(['reconcileAfter' => '30']))->reconcileAfterMinutes());
});

it('sandbox flag maps to environment', static function (): void {
    assertSame(Environment::Live, (new Settings([]))->environment());
    assertSame(Environment::Sandbox, (new Settings(['sandbox' => 'on']))->environment());
});

echo "\n\033[1mEndpoints\033[0m\n";

it('v2 base url', static function (): void {
    assertSame(
        'https://tokenized.pay.bka.sh/v2/tokenized-checkout/',
        (new Endpoints(ApiVersion::V2, Environment::Live))->baseUrl()
    );
});

it('v1 sandbox base url', static function (): void {
    assertSame(
        'https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout/',
        (new Endpoints(ApiVersion::V1, Environment::Sandbox))->baseUrl()
    );
});

it('org balance is v2-only', static function (): void {
    assertSame(true, (new Endpoints(ApiVersion::V2, Environment::Live))->supports('org.balance'));
    assertSame(false, (new Endpoints(ApiVersion::V1, Environment::Live))->supports('org.balance'));
});

echo "\n\033[1mResponse parsing\033[0m\n";

it('v2 identifiers are read', static function (): void {
    $r = PaymentResult::fromArray([
        'paymentId'         => 'TR001',
        'trxId'             => 'ABC123',
        'agreementId'       => 'AGR1',
        'signature'         => 'sig123',
        'transactionStatus' => 'Completed',
    ]);

    assertSame('TR001', $r->paymentId);
    assertSame('ABC123', $r->trxId);
    assertSame('AGR1', $r->agreementId);
    assertSame(true, $r->isCompleted());
});

it('v1 uppercase identifiers are read', static function (): void {
    $r = PaymentResult::fromArray([
        'paymentID'   => 'TR002',
        'trxID'       => 'DEF456',
        'agreementID' => 'AGR2',
    ]);

    assertSame('TR002', $r->paymentId);
    assertSame('DEF456', $r->trxId);
    assertSame('AGR2', $r->agreementId);
});

it('v1 signature is recovered from successCallbackURL', static function (): void {
    // v1 has no top-level `signature`; it exists only inside the callback URL.
    $r = PaymentResult::fromArray([
        'paymentID'          => 'TR003',
        'successCallbackURL' => 'https://x.test/cb?paymentID=TR003&status=success&signature=eYg0uYxmUe',
    ]);

    assertSame('eYg0uYxmUe', $r->signature);
});

it('missing signature stays null rather than guessing', static function (): void {
    assertSame(null, PaymentResult::fromArray(['paymentID' => 'TR004'])->signature);
});

echo "\n\033[1mToken expiry\033[0m\n";

it('token expiring within the skew is treated as expired', static function (): void {
    $set = new TokenSet('tok', null, time() + 60);

    assertSame(true, $set->isExpired());
    assertSame(false, $set->isUsable());
});

it('fresh token is usable', static function (): void {
    assertSame(true, (new TokenSet('tok', null, time() + 3600))->isUsable());
});

it('empty token is never usable', static function (): void {
    assertSame(false, (new TokenSet('', null, time() + 3600))->isUsable());
});

echo "\n\033[1mCallback nonce\033[0m\n";

it('matching nonce verifies', static function (): void {
    $n = Nonce::generate();

    assertSame(true, Nonce::matches($n, $n));
});

it('different nonce is rejected', static function (): void {
    assertSame(false, Nonce::matches(Nonce::generate(), Nonce::generate()));
});

it('empty or null nonce is never a match', static function (): void {
    // Guards the case where a payment row has no stored nonce: an attacker
    // supplying an empty signature must not authenticate by accident.
    assertSame(false, Nonce::matches('', ''));
    assertSame(false, Nonce::matches(null, 'abc'));
    assertSame(false, Nonce::matches('abc', null));
    assertSame(false, Nonce::matches('abc', ''));
});

it('nonce is long enough to be unguessable', static function (): void {
    assertSame(32, strlen(Nonce::generate()));
});

echo "\n\033[1mLanguage\033[0m\n";

it('english strings load', static function (): void {
    Lang::setLocale('english');

    assertSame('Pay with bKash', Lang::get('pay_button'));
});

it('bangla strings load', static function (): void {
    Lang::setLocale('bangla');

    assertSame('বিকাশে পেমেন্ট করুন', Lang::get('pay_button'));
});

it('bangla falls back to english for untranslated keys', static function (): void {
    Lang::setLocale('bangla');

    // Deliberately not translated in bangla.php.
    assertSame('No bKash payment record was found for that transaction.', Lang::get('refund_no_record'));
});

it('bkash error codes resolve from the table', static function (): void {
    Lang::setLocale('english');

    assertSame(
        'Insufficient balance in your bKash account.',
        Lang::bkashError(new ApiError('2023', 'Insufficient Balance', null, null, 400))
    );
});

it('bkash bangla text is preferred when the API supplies it', static function (): void {
    Lang::setLocale('bangla');

    // V2 returns errorMessageBn; bKash's own wording beats ours.
    assertSame(
        'বিকাশ বার্তা',
        Lang::bkashError(new ApiError('2023', 'Insufficient Balance', 'বিকাশ বার্তা', null, 400))
    );
});

it('unknown codes fall back to the API message', static function (): void {
    Lang::setLocale('english');

    assertSame(
        'Something unusual',
        Lang::bkashError(new ApiError('4321', 'Something unusual', null, null, 400))
    );
});

it('a bad-credential 9999 is explained, not echoed', static function (): void {
    Lang::setLocale('english');

    // bKash says "System error" for wrong credentials, which tells an admin
    // nothing. Our table has to be the one that answers.
    $message = Lang::bkashError(new ApiError('9999', 'System error', null, null, 200));

    if (!str_contains($message, 'credentials')) {
        throw new RuntimeException("expected a credentials hint, got: $message");
    }
});

it('every message key the module emits is defined', static function (): void {
    // These are the keys passed to Lang::get() from PaymentService,
    // SettlementResult and the callback router. A missing one renders as an
    // empty notice, which is silent and easy to miss in manual testing.
    $keys = [
        'paid', 'already_paid', 'pending_review', 'payment_cancelled',
        'payment_failed', 'payment_incomplete', 'underpaid', 'unexpected',
        'invalid_request', 'session_expired', 'gateway_unavailable',
        'nothing_to_pay', 'currency_mismatch', 'duplicate',
        'refund_no_record', 'refund_too_large', 'pay_button',
        'saved_wallets', 'use_another_number', 'save_wallet', 'remove_wallet',
        'agreement_saved', 'agreement_removed', 'agreement_failed',
        'surcharge_notice',
        'agreement_exists', 'agreement_exists_bkash', 'agreement_remove_failed',
    ];

    foreach (['english', 'bangla'] as $locale) {
        Lang::setLocale($locale);

        foreach ($keys as $key) {
            if (Lang::get($key) === '') {
                throw new RuntimeException("[$locale] missing message key: $key");
            }
        }
    }
});

Lang::setLocale(null);

echo "\n\033[1mSettlement outcomes\033[0m\n";

it('settled is ok and terminal', static function (): void {
    $r = SettlementResult::settled(42, 'TRX1');

    assertSame(true, $r->ok);
    assertSame(PaymentState::Settled, $r->state);
    assertSame(42, $r->invoiceId);
    assertSame(true, $r->state->isTerminal());
});

it('duplicate callbacks report success, not failure', static function (): void {
    // A customer refreshing the return URL must not see an error.
    assertSame(true, SettlementResult::alreadySettled(42, 'TRX1')->ok);
});

it('pending is not ok but not failed either', static function (): void {
    $r = SettlementResult::pending(42);

    assertSame(false, $r->ok);
    assertSame(true, $r->state->isPending());
    assertSame(false, $r->state->isTerminal());
});

it('underpaid still counts as received money', static function (): void {
    assertSame(true, SettlementResult::underpaid(42, 'TRX1')->ok);
});

it('authorized is pending capture, not settled', static function (): void {
    $r = SettlementResult::authorized(42, 'TRX1');

    assertSame(PaymentState::Authorized, $r->state);
    assertSame(true, $r->state->isPending());
});

echo "\n\033[1mSNS certificate URL trust\033[0m\n";

it('accepts a genuine SNS certificate URL', static function (): void {
    assertSame(true, SnsVerifier::isTrustedCertUrl(
        'https://sns.ap-southeast-1.amazonaws.com/SimpleNotificationService-abc123.pem'
    ));
});

it('rejects a lookalike host suffix', static function (): void {
    // The classic bypass: attacker registers a domain ending in the expected
    // string. Anchoring the pattern is what stops it.
    assertSame(false, SnsVerifier::isTrustedCertUrl(
        'https://sns.us-east-1.amazonaws.com.evil.test/cert.pem'
    ));
});

it('rejects the expected host appearing in the path', static function (): void {
    assertSame(false, SnsVerifier::isTrustedCertUrl(
        'https://evil.test/sns.us-east-1.amazonaws.com/cert.pem'
    ));
});

it('rejects a host prefix trick', static function (): void {
    assertSame(false, SnsVerifier::isTrustedCertUrl(
        'https://notsns.us-east-1.amazonaws.com/cert.pem'
    ));
});

it('rejects plain http', static function (): void {
    assertSame(false, SnsVerifier::isTrustedCertUrl(
        'http://sns.us-east-1.amazonaws.com/cert.pem'
    ));
});

it('rejects a non-pem file', static function (): void {
    assertSame(false, SnsVerifier::isTrustedCertUrl(
        'https://sns.us-east-1.amazonaws.com/cert.txt'
    ));
});

it('rejects junk', static function (): void {
    assertSame(false, SnsVerifier::isTrustedCertUrl(''));
    assertSame(false, SnsVerifier::isTrustedCertUrl('not a url'));
    assertSame(false, SnsVerifier::isTrustedCertUrl('javascript:alert(1)'));
});

it('subscribe URLs are held to the same hosts', static function (): void {
    assertSame(true, SnsVerifier::isTrustedSubscribeUrl(
        'https://sns.ap-southeast-1.amazonaws.com/?Action=ConfirmSubscription&Token=x'
    ));
    assertSame(false, SnsVerifier::isTrustedSubscribeUrl('https://evil.test/?Action=ConfirmSubscription'));
});

echo "\n\033[1mSNS message parsing\033[0m\n";

it('canonical string uses SNS field order for notifications', static function (): void {
    $message = SnsMessage::fromJson(json_encode([
        'Type'      => 'Notification',
        'MessageId' => 'mid-1',
        'TopicArn'  => 'arn:aws:sns:x',
        'Message'   => '{"trxID":"ABC"}',
        'Timestamp' => '2026-07-28T00:00:00.000Z',
        'Signature' => 'sig',
    ]));

    // Order is part of the signing contract; sorting or reordering breaks
    // verification for every message.
    assertSame(
        "Message\n{\"trxID\":\"ABC\"}\nMessageId\nmid-1\nTimestamp\n2026-07-28T00:00:00.000Z\n"
        . "TopicArn\narn:aws:sns:x\nType\nNotification\n",
        $message->stringToSign()
    );
});

it('subscription confirmations sign Token and SubscribeURL instead', static function (): void {
    $message = SnsMessage::fromJson(json_encode([
        'Type'         => 'SubscriptionConfirmation',
        'MessageId'    => 'mid-2',
        'Token'        => 'tok',
        'TopicArn'     => 'arn:aws:sns:x',
        'Message'      => 'confirm me',
        'SubscribeURL' => 'https://sns.ap-southeast-1.amazonaws.com/?x=1',
        'Timestamp'    => '2026-07-28T00:00:00.000Z',
    ]));

    assertSame(
        "Message\nconfirm me\nMessageId\nmid-2\n"
        . "SubscribeURL\nhttps://sns.ap-southeast-1.amazonaws.com/?x=1\n"
        . "Timestamp\n2026-07-28T00:00:00.000Z\nToken\ntok\n"
        . "TopicArn\narn:aws:sns:x\nType\nSubscriptionConfirmation\n",
        $message->stringToSign()
    );
});

it('transaction payload is decoded from the Message string', static function (): void {
    $message = SnsMessage::fromJson(json_encode([
        'Type'    => 'Notification',
        'Message' => json_encode([
            'trxID'                 => 'BKH123',
            'transactionStatus'     => 'Completed',
            'merchantInvoiceNumber' => 'INV42-1',
            'amount'                => '1018.85',
        ]),
    ]));

    $transaction = $message->transaction();

    assertSame('BKH123', $transaction['trxID']);
    assertSame('INV42-1', $transaction['merchantInvoiceNumber']);
});

it('malformed bodies are rejected, not guessed at', static function (): void {
    assertSame(null, SnsMessage::fromJson('not json'));
    assertSame(null, SnsMessage::fromJson('{}'));
    assertSame(null, SnsMessage::fromJson('[]'));
});

echo "\n\033[1mWHMCS version gating\033[0m\n";

it('parses the major version from common formats', static function (): void {
    Whmcs::setVersion('v9.0.1');
    assertSame(9, Whmcs::majorVersion());

    Whmcs::setVersion('8.13.1-release.1');
    assertSame(8, Whmcs::majorVersion());
});

Whmcs::setVersion(null);

echo "\n\033[1mWallet masking\033[0m\n";

it('masks the middle of a bKash number', static function (): void {
    assertSame('017•••••567', PayerReference::mask('01770618567'));
});

it('falls back to the payer reference', static function (): void {
    assertSame('017•••••567', PayerReference::mask(null, '01770618567'));
});

it('never leaks a short or missing value', static function (): void {
    assertSame('bKash wallet', PayerReference::mask(null, null));
    assertSame('bKash wallet', PayerReference::mask('', ''));
    assertSame('bKash wallet', PayerReference::mask('12'));
});

it('short values are not half-masked into a wrong-looking number', static function (): void {
    // Below 8 digits the head and tail overlap: '12345' would otherwise render
    // as '123345', which leaks everything AND looks like a real number.
    foreach (['12345', '1234567', '42'] as $short) {
        assertSame('bKash wallet', PayerReference::mask($short), "input $short");
    }
});

it('strips non-digits before masking', static function (): void {
    // A number stored as "+880 1770-618567" must not render punctuation as
    // though it were part of the wallet number.
    assertSame('880•••••••567', PayerReference::mask('+880 1770-618567'));
});

echo "\n\033[1mSaved wallets\033[0m\n";

const OLD_PHONE = '01770618567';
const NEW_PHONE = '01999999999';

/** One BDT client (id 7) with one unpaid invoice (id 42), nothing saved. */
function walletFixture(): array
{
    Capsule::$rows = [
        'tblclients'  => [1 => ['id' => 7, 'phonenumber' => OLD_PHONE]],
        'tblinvoices' => [1 => ['id' => 42, 'userid' => 7, 'status' => 'Unpaid', 'total' => '1000.00',
            'paymentmethod' => 'dctitbkash', 'duedate' => '2027-01-05', 'code' => 'BDT']],
    ];

    $settings = new Settings(['type' => 'Invoices', 'systemurl' => 'https://my.test/']);
    $logger   = new Logger('dctitbkash', false);
    $api      = new FakeBkashApi();

    return [
        $api,
        new AgreementService($settings, $api, new AgreementRepository(), $logger),
        new PaymentService(
            $settings,
            $api,
            new PaymentRepository(),
            new InvoiceService($settings, $logger),
            new FeeService($settings, $logger, new ArrayKeyValueStore()),
            $logger
        ),
        new WalletPage($settings, new AgreementRepository()),
    ];
}

function latestAgreement(): object
{
    return Capsule::table(AgreementRepository::TABLE)->orderBy('id', 'desc')->first();
}

function saveWallet(AgreementService $service): object
{
    $service->start(7);
    assertSame('agreement_saved', $service->complete(latestAgreement()));

    return latestAgreement();
}

/** The message key start() refuses with. */
function refusedWith(AgreementService $service): string
{
    try {
        $service->start(7);
    } catch (AgreementExistsException $e) {
        return $e->messageKey;
    }

    throw new RuntimeException('expected start() to refuse');
}

it('a saved wallet pays with the reference it was saved under', static function (): void {
    [$api, $agreements, $payments] = walletFixture();
    $saved = saveWallet($agreements);

    // The customer changes their WHMCS phone number; their bKash account is
    // the same one.
    Capsule::table('tblclients')->where('id', 7)->update(['phonenumber' => NEW_PHONE]);

    $payments->start(42, 7, $agreements->resolveOwned(7, $saved->agreement_id));

    assertSame($saved->agreement_id, $api->payment->agreementId);
    assertSame(OLD_PHONE, $api->payment->payerReference, 'sent to bKash');
    assertSame(OLD_PHONE, Capsule::table(PaymentRepository::TABLE)->first()->payer_reference, 'recorded');
});

it('paying without a saved wallet uses the current phone number', static function (): void {
    [$api, , $payments] = walletFixture();
    Capsule::table('tblclients')->where('id', 7)->update(['phonenumber' => NEW_PHONE]);

    $payments->start(42, 7);

    assertSame(null, $api->payment->agreementId);
    assertSame(NEW_PHONE, $api->payment->payerReference);
});

it('a wallet row without a reference falls back to the phone number', static function (): void {
    walletFixture();

    foreach ([null, '', ' '] as $missing) {
        assertSame(OLD_PHONE, PayerReference::forAgreement(
            (object) ['client_id' => 7, 'payer_reference' => $missing]
        ));
    }
});

it('another client\'s wallet is never resolved', static function (): void {
    [, $agreements] = walletFixture();
    $saved = saveWallet($agreements);

    assertSame(null, $agreements->resolveOwned(8, $saved->agreement_id));
    assertSame(false, $agreements->cancel(8, $saved->agreement_id));
    assertSame(1, count($agreements->activeFor(7)));
});

it('an unfinished wallet is never resolved', static function (): void {
    [, $agreements] = walletFixture();
    $agreements->start(7);

    assertSame(null, $agreements->resolveOwned(7, latestAgreement()->agreement_id));
});

it('a second wallet is refused until the first is removed', static function (): void {
    [, $agreements] = walletFixture();
    $saved = saveWallet($agreements);

    assertSame('agreement_exists', refusedWith($agreements));

    assertSame(true, $agreements->cancel(7, $saved->agreement_id));
    $agreements->start(7);
});

it('saving in two tabs leaves one wallet', static function (): void {
    [$api, $agreements] = walletFixture();

    $agreements->start(7);
    $first = latestAgreement();
    $agreements->start(7);
    $second = latestAgreement();

    assertSame('agreement_saved', $agreements->complete($first));
    assertSame('agreement_exists', $agreements->complete($second));
    assertSame(1, $api->executed);
    assertSame(1, count($agreements->activeFor(7)));
});

it('refreshing the return page still reports success', static function (): void {
    [$api, $agreements] = walletFixture();
    $saved = saveWallet($agreements);

    assertSame('agreement_saved', $agreements->complete($saved));
    assertSame(1, $api->executed);
});

it('bKash error 2050 is explained at either step', static function (): void {
    [$api, $agreements] = walletFixture();
    $api->reject = ['createAgreement' => '2050'];
    assertSame('agreement_exists_bkash', refusedWith($agreements));

    $api->reject = [];
    $agreements->start(7);
    $api->reject = ['executeAgreement' => '2050'];
    assertSame('agreement_exists_bkash', $agreements->complete(latestAgreement()));

    $agreements->start(7);
    $api->reject = ['executeAgreement' => '2054'];
    assertSame('agreement_failed', $agreements->complete(latestAgreement()));
});

it('older extra wallets are kept and stay removable', static function (): void {
    [, $agreements, , $page] = walletFixture();
    saveWallet($agreements);
    Capsule::table(AgreementRepository::TABLE)->insert([
        'agreement_id' => 'OLDER', 'client_id' => 7, 'payer_reference' => OLD_PHONE,
        'status' => 'active', 'created_at' => '2026-08-01 10:00:00',
    ]);

    assertSame(2, count($page->variables(7)['wallets']));
    assertSame(true, $agreements->cancel(7, 'OLDER'));
    assertSame(1, count($page->variables(7)['wallets']));
});

it('a wallet is removed here even if bKash refuses', static function (): void {
    [$api, $agreements] = walletFixture();
    $saved = saveWallet($agreements);
    $api->reject = ['cancelAgreement' => '2055'];

    assertSame(true, $agreements->cancel(7, $saved->agreement_id));
    assertSame([], $agreements->activeFor(7));
});

it('the payment methods page gets what it needs', static function (): void {
    [, $agreements, , $page] = walletFixture();

    assertSame(true, $page->variables(7)['canSave']);

    saveWallet($agreements);
    $data = $page->variables(7, 'agreement_saved');

    assertSame(false, $data['canSave']);
    assertSame('017•••••567', $data['wallets'][0]['number']);
    assertSame('https://my.test/modules/gateways/callback/dctitbkash.php', $data['action']);
    assertSame(true, $data['isSuccess']);
    assertSame(Lang::get('agreement_saved'), $data['message']);

    assertSame([], $page->variables(8)['wallets'], 'another client');
    assertSame(null, $page->variables(0), 'not logged in');
});

it('the payment methods page ignores unknown messages', static function (): void {
    [, , , $page] = walletFixture();

    foreach (['paid', 'bkash', '<script>', ''] as $key) {
        assertSame('', $page->variables(7, $key)['message'], $key);
    }
});

it('nothing is offered when saving is off or the gateway inactive', static function (): void {
    foreach ([['type' => 'Invoices', 'agreements' => 'off'], []] as $params) {
        assertSame(null, (new WalletPage(new Settings($params), new AgreementRepository()))->variables(7));
    }
});

it('the return address is the payment methods page', static function (): void {
    [$api, $agreements, , $page] = walletFixture();

    assertSame('https://my.test/index.php?rp=/account/paymentmethods', $page->url());
    assertSame(
        'https://my.test/index.php?rp=/account/paymentmethods&bkashMsg=agreement_saved',
        $page->url('agreement_saved')
    );

    // No invoice travels as inv=0, which the callback reads as this page.
    $agreements->start(7);
    assertSame(true, str_ends_with($api->agreementCallback, '&inv=0'));
});

Capsule::$rows = [];

echo "\n\033[1mClass loading\033[0m\n";

it('every class resolves with its imports', static function (): void {
    // Catches missing `use` statements and namespace/path mismatches that
    // php -l cannot see.
    $root  = dirname(__DIR__) . '/modules/gateways/dctitbkash/src';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

    $broken = [];

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $relative = str_replace([$root . DIRECTORY_SEPARATOR, '/', '.php'], ['', '\\', ''], $file->getPathname());
        $relative = str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
        $class    = 'DCTIT\\Bkash\\' . $relative;

        if (!class_exists($class) && !interface_exists($class) && !enum_exists($class)) {
            $broken[] = $class;
        }
    }

    if ($broken !== []) {
        throw new RuntimeException('did not load: ' . implode(', ', $broken));
    }
});

printf("\n\033[1m%d passed, %d failed\033[0m\n", $passed, $failed);

exit($failed === 0 ? 0 : 1);
