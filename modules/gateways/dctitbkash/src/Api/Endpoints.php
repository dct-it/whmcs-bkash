<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Enum\Environment;
use InvalidArgumentException;

/**
 * Logical endpoint name → concrete URL, per API generation.
 *
 * Every path below was verified live against the bKash sandbox rather than
 * taken from the developer portal, which still documents v1 only.
 */
final class Endpoints
{
    /** @var array<string,string> */
    private const V2 = [
        'token.grant'              => 'auth/grant-token',
        'token.refresh'            => 'auth/refresh-token',

        'payment.create'           => 'payment/create',
        'payment.execute'          => 'payment/execute/',
        'payment.capture'          => 'payment/capture/',
        'payment.void'             => 'payment/void/',
        'payment.query'            => 'query/payment',

        // V2 replaced v1's `mode` field with dedicated paths.
        'agreementPayment.create'  => 'payment-with-agreement/create',
        'agreementPayment.execute' => 'payment-with-agreement/execute/',
        'agreementPayment.capture' => 'payment-with-agreement/capture/',
        'agreementPayment.void'    => 'payment-with-agreement/void/',

        'agreement.create'         => 'agreement/create/',
        'agreement.execute'        => 'agreement/execute/',
        'agreement.query'          => 'query/agreement',
        'agreement.cancel'         => 'agreement/cancel',

        'refund.create'            => 'refund/payment/transaction/',
        'refund.status'            => 'refund/payment/status/',

        'transaction.search'       => 'general/search-transaction/',
        'org.balance'              => 'query/organization-balance',
    ];

    /** @var array<string,string> */
    private const V1 = [
        'token.grant'              => 'token/grant',
        'token.refresh'            => 'token/refresh',

        // v1 funnels agreement-create, payment-create and payment-with-agreement
        // through one path, distinguished by `mode`.
        'payment.create'           => 'create',
        'payment.execute'          => 'execute',
        'payment.capture'          => 'payment/confirm/capture',
        'payment.void'             => 'payment/confirm/void',
        'payment.query'            => 'payment/status',

        'agreementPayment.create'  => 'create',
        'agreementPayment.execute' => 'execute',
        'agreementPayment.capture' => 'payment/confirm/capture',
        'agreementPayment.void'    => 'payment/confirm/void',

        'agreement.create'         => 'create',
        'agreement.execute'        => 'execute',
        'agreement.query'          => 'agreement/status',
        'agreement.cancel'         => 'agreement/cancel',

        'refund.create'            => 'payment/refund',
        'refund.status'            => 'payment/refund',

        'transaction.search'       => 'general/searchTransaction',
        // org.balance is intentionally absent: the tokenized product on v1
        // returns 403 at the API gateway for it.
    ];

    public function __construct(
        private readonly ApiVersion $version,
        private readonly Environment $environment,
    ) {
    }

    public function baseUrl(): string
    {
        return sprintf(
            'https://tokenized.%s.bka.sh/%s/',
            $this->environment->host(),
            $this->version->basePath()
        );
    }

    public function url(string $key): string
    {
        $map = $this->version === ApiVersion::V2 ? self::V2 : self::V1;

        if (!isset($map[$key])) {
            throw new InvalidArgumentException(sprintf(
                'Endpoint "%s" is not available on bKash %s.',
                $key,
                $this->version->value
            ));
        }

        return $this->baseUrl() . $map[$key];
    }

    public function supports(string $key): bool
    {
        $map = $this->version === ApiVersion::V2 ? self::V2 : self::V1;

        return isset($map[$key]);
    }

    /** Grant-token URL for an arbitrary version — used by VersionDetector. */
    public static function grantTokenUrl(ApiVersion $version, Environment $environment): string
    {
        return (new self($version, $environment))->url('token.grant');
    }
}
