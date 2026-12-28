<?php

/**
 * Offline conformance check for the API layer.
 *
 * Exercises every adapter method against the bKash sandbox without WHMCS in
 * the picture, so a broken endpoint path or renamed field shows up here rather
 * than during a real checkout.
 *
 * Usage:
 *   php tools/sandbox-check.php                 # bKash's public sandbox creds
 *   php tools/sandbox-check.php --version=v2    # pin a generation
 *   BKASH_USERNAME=... BKASH_PASSWORD=... php tools/sandbox-check.php
 *
 * The env vars are BKASH_-prefixed deliberately: a bare USERNAME collides with
 * a standard Windows environment variable and silently authenticates as the
 * logged-in user.
 *
 * Payments cannot be completed headlessly (the PIN step is a browser flow), so
 * execute/capture/void/refund are asserted to reach bKash and return a
 * *recognised* rejection — proving path and body shape are right — rather than
 * asserting success.
 */

declare(strict_types=1);

require __DIR__ . '/../modules/gateways/dctitbkash/autoload.php';
require __DIR__ . '/ArrayKeyValueStore.php';

use DCTIT\Bkash\Api\ApiFactory;
use DCTIT\Bkash\Api\Credentials;
use DCTIT\Bkash\Api\Dto\CreatePaymentRequest;
use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Enum\Environment;
use DCTIT\Bkash\Exception\ApiException;
use DCTIT\Bkash\Exception\BkashException;
use DCTIT\Bkash\Exception\TokenException;
use DCTIT\Bkash\Http\HttpClient;
use DCTIT\Bkash\Support\Logger;
use DCTIT\Bkash\Tools\ArrayKeyValueStore;

// bKash publishes these for public sandbox testing.
$credentials = new Credentials(
    appKey: getenv('BKASH_APP_KEY') ?: '4f6o0cjiki2rfm34kfdadl1eqq',
    appSecret: getenv('BKASH_APP_SECRET') ?: '2is7hdktrekvrbljjh44ll3d9l1dtjo4pasmjvs5vl5qr3fug4b',
    username: getenv('BKASH_USERNAME') ?: 'sandboxTokenizedUser02',
    password: getenv('BKASH_PASSWORD') ?: 'sandboxTokenizedUser02@12345',
);

$pinned = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--version=')) {
        $pinned = ApiVersion::tryFrom(substr($arg, 10));
    }
}

$passed = 0;
$failed = 0;

function check(string $name, callable $fn): void
{
    global $passed, $failed;

    try {
        $detail = $fn();
        $passed++;
        printf("  \033[32mPASS\033[0m  %-34s %s\n", $name, $detail ?? '');
    } catch (Throwable $e) {
        $failed++;
        printf("  \033[31mFAIL\033[0m  %-34s %s\n", $name, $e->getMessage());
    }
}

/** Assert the call reached bKash and was rejected for the expected reason. */
function expectRejection(callable $fn, array $codes): string
{
    try {
        $fn();
    } catch (ApiException $e) {
        if (!in_array($e->code(), $codes, true)) {
            throw new RuntimeException(sprintf(
                'expected one of [%s], got %s (%s)',
                implode(', ', $codes),
                $e->code(),
                $e->getMessage()
            ));
        }

        return sprintf('rejected %s "%s" as expected', $e->code(), $e->getMessage());
    }

    throw new RuntimeException('expected a rejection but the call succeeded');
}

$http    = new HttpClient(new Logger('dctitbkash', false));
$store   = new ArrayKeyValueStore();
$factory = new ApiFactory($http, $store, new Logger('dctitbkash', false));

$versions = $pinned !== null ? [$pinned] : [ApiVersion::V2, ApiVersion::V1];

foreach ($versions as $version) {
    printf("\n\033[1m%s\033[0m  (%s)\n", $version->label(), $version->basePath());

    $api = $factory->make($credentials, Environment::Sandbox, $version);

    $paymentId = null;

    check('token grant', static function () use ($api): string {
        // A business-level rejection proves the token was accepted. Only a
        // TokenException means the credential handshake itself failed —
        // without that distinction a bad credential (which v1 reports as
        // HTTP 200 + statusCode 9999) looks like an ordinary rejection and
        // silently poisons every later assertion.
        try {
            $api->queryPayment('DOES-NOT-EXIST');
        } catch (TokenException $e) {
            throw new RuntimeException('credentials rejected: ' . $e->getMessage());
        } catch (ApiException) {
            return 'authenticated';
        }

        return 'authenticated';
    });

    check('token reused from cache', static function () use ($store, $version, $credentials): string {
        $key = sprintf('token:%s:%s', $version->value, $credentials->fingerprint());

        if ($store->get($key) === null) {
            throw new RuntimeException('token was not cached');
        }

        return 'cached until ' . date('H:i:s', (int) $store->get($key)['expires_at']);
    });

    check('queryPayment rejects bad id', static fn (): string => expectRejection(
        static fn () => $api->queryPayment('DOES-NOT-EXIST'),
        ['2002']
    ));

    check('createPayment', static function () use ($api, &$paymentId): string {
        $result = $api->createPayment(new CreatePaymentRequest(
            amount: '100.00',
            merchantInvoiceNumber: 'CHK-' . random_int(100000, 999999),
            callbackUrl: 'https://example.com/callback',
            payerReference: '01770618567',
        ));

        if ($result->paymentId === '') {
            throw new RuntimeException('no paymentId returned');
        }

        if ($result->bkashUrl === null) {
            throw new RuntimeException('no bkashURL returned');
        }

        // The signature is what proves callback authenticity, so a missing one
        // is a hard failure on both generations — v1 only exposes it inside
        // successCallbackURL, which PaymentResult has to recover.
        if ($result->signature === null) {
            throw new RuntimeException('no callback signature recovered');
        }

        $paymentId = $result->paymentId;

        return sprintf('%s sig=%s', $result->paymentId, $result->signature);
    });

    check('queryPayment (real id)', static function () use ($api, &$paymentId): string {
        if ($paymentId === null) {
            throw new RuntimeException('skipped — createPayment did not yield an id');
        }

        $result = $api->queryPayment($paymentId);

        if (!$result->isInitiated()) {
            throw new RuntimeException('expected Initiated, got ' . (string) $result->transactionStatus);
        }

        return 'status=' . $result->transactionStatus;
    });

    check('executePayment (unauthenticated)', static function () use ($api, &$paymentId): string {
        if ($paymentId === null) {
            throw new RuntimeException('skipped — createPayment did not yield an id');
        }

        // The customer never entered a PIN, so bKash must refuse to execute.
        return expectRejection(
            static fn () => $api->executePayment($paymentId),
            ['2056', '2062']
        );
    });

    check('capturePayment path', static fn (): string => expectRejection(
        static fn () => $api->capturePayment('BOGUSPAYMENTID'),
        ['2002', '2056']
    ));

    check('voidPayment path', static fn (): string => expectRejection(
        static fn () => $api->voidPayment('BOGUSPAYMENTID'),
        ['2002', '2056']
    ));

    check('searchTransaction', static fn (): string => expectRejection(
        static fn () => $api->searchTransaction('BOGUSTRX01'),
        ['2033']
    ));

    check('refund body shape', static fn (): string => expectRejection(
        static fn () => $api->refund('BOGUSPAY', 'BOGUSTRX01', '10.00', 'invoice', 'test'),
        ['2002', '2033']
    ));

    check('refundStatus body shape', static fn (): string => expectRejection(
        static fn () => $api->refundStatus('BOGUSPAY', 'BOGUSTRX01'),
        ['2002', '2033', '2127']
    ));

    $agreement = null;

    check('createAgreement', static function () use ($api, &$agreement): string {
        $result = $api->createAgreement('01770618567', 'https://example.com/callback');

        if ($result->bkashUrl === null) {
            throw new RuntimeException('no bkashURL returned');
        }

        $agreement = $result;

        return sprintf('agreementId=%s', $result->agreementId ?? 'deferred (v1)');
    });

    check('executeAgreement body shape', static function () use ($api, &$agreement): string {
        if ($agreement === null) {
            throw new RuntimeException('skipped — createAgreement did not run');
        }

        // The customer has not authorised the agreement, so bKash must refuse —
        // but it must refuse with a *state* error, not "Invalid request body",
        // which is what a wrong identifier produces. V2 keys on agreementId,
        // v1 on paymentId; getting that backwards is silent until a real
        // customer tries to save a wallet.
        return expectRejection(
            static fn () => $api->executeAgreement(
                (string) $agreement->paymentId,
                $agreement->agreementId
            ),
            ['2054', '2116', '2052', '2055']
        );
    });

    check('queryAgreement rejects bad id', static fn (): string => expectRejection(
        static fn () => $api->queryAgreement('BOGUS-AGREEMENT'),
        ['2051']
    ));

    check('cancelAgreement rejects bad id', static fn (): string => expectRejection(
        static fn () => $api->cancelAgreement('BOGUS-AGREEMENT'),
        ['2051']
    ));

    check('organizationBalance', static function () use ($api): string {
        if (!$api->supportsOrganizationBalance()) {
            try {
                $api->organizationBalance();
            } catch (BkashException) {
                return 'unsupported on this version (correctly refused)';
            }

            throw new RuntimeException('should have refused on v1');
        }

        $balance = $api->organizationBalance();

        if (!isset($balance['organizationBalance'])) {
            throw new RuntimeException('unexpected balance payload');
        }

        return 'accounts=' . count($balance['organizationBalance']);
    });
}

printf("\n\033[1m%d passed, %d failed\033[0m\n", $passed, $failed);

exit($failed === 0 ? 0 : 1);
