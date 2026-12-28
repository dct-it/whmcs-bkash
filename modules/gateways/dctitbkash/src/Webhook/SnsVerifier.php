<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Webhook;

use DCTIT\Bkash\Api\KeyValueStore;
use DCTIT\Bkash\Http\HttpClient;
use DCTIT\Bkash\Support\Logger;
use Throwable;

/**
 * Verifies that an SNS message really came from AWS.
 *
 * This is the security boundary for the whole webhook: a forged notification
 * that passes here marks invoices paid. Two things matter and neither is
 * optional:
 *
 *   1. The SigningCertURL host must be an amazonaws.com SNS endpoint. Skipping
 *      this is the classic SNS vulnerability — an attacker otherwise points
 *      the URL at a certificate they control and signs whatever they like.
 *   2. The signature must verify against the canonical string, with the signed
 *      fields in SNS's exact order.
 */
final class SnsVerifier
{
    /** Matches sns.<region>.amazonaws.com and the China partition. */
    private const HOST_PATTERN = '/^sns\.[a-zA-Z0-9\-]{3,}\.amazonaws\.com(\.cn)?$/';

    private const CERT_TTL = 604800; // 7 days

    public function __construct(
        private readonly HttpClient $http,
        private readonly KeyValueStore $cache,
        private readonly Logger $logger,
    ) {
    }

    public function verify(SnsMessage $message): bool
    {
        $certUrl = $message->signingCertUrl();

        if (!self::isTrustedCertUrl($certUrl)) {
            $this->logger->event('Webhook rejected — untrusted SigningCertURL', ['url' => $certUrl]);

            return false;
        }

        $algorithm = match ($message->signatureVersion()) {
            '1'     => OPENSSL_ALGO_SHA1,
            '2'     => OPENSSL_ALGO_SHA256,
            default => null,
        };

        if ($algorithm === null) {
            $this->logger->event('Webhook rejected — unsupported SignatureVersion', [
                'version' => $message->signatureVersion(),
            ]);

            return false;
        }

        $certificate = $this->certificate($certUrl);

        if ($certificate === null) {
            return false;
        }

        $signature = base64_decode($message->signature(), true);

        if ($signature === false || $signature === '') {
            return false;
        }

        try {
            $result = openssl_verify($message->stringToSign(), $signature, $certificate, $algorithm);
        } catch (Throwable $e) {
            $this->logger->event('Webhook signature check errored', ['error' => $e->getMessage()]);

            return false;
        }

        if ($result !== 1) {
            $this->logger->event('Webhook rejected — signature mismatch', [
                'type'       => $message->type(),
                'message_id' => $message->get('MessageId'),
            ]);
        }

        return $result === 1;
    }

    /**
     * A URL is only trusted if it is https, on an SNS amazonaws.com host, and
     * ends in .pem. All three, no exceptions.
     */
    public static function isTrustedCertUrl(string $url): bool
    {
        $parsed = parse_url($url);

        if (!is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            return false;
        }

        return $parsed['scheme'] === 'https'
            && str_ends_with(strtolower($url), '.pem')
            && preg_match(self::HOST_PATTERN, $parsed['host']) === 1;
    }

    /** SubscribeURL must be on the same trusted hosts before we ever call it. */
    public static function isTrustedSubscribeUrl(string $url): bool
    {
        $parsed = parse_url($url);

        if (!is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            return false;
        }

        return $parsed['scheme'] === 'https'
            && preg_match(self::HOST_PATTERN, $parsed['host']) === 1;
    }

    /**
     * Fetch the signing certificate, cached.
     *
     * AWS rotates these rarely; the official sample re-downloads on every
     * notification, which adds a round trip to every webhook and hammers AWS.
     */
    private function certificate(string $url): ?string
    {
        $key    = 'sns_cert:' . substr(hash('sha256', $url), 0, 24);
        $cached = $this->cache->get($key);

        if (is_array($cached)
            && !empty($cached['pem'])
            && (time() - (int) ($cached['fetched_at'] ?? 0)) < self::CERT_TTL
        ) {
            return (string) $cached['pem'];
        }

        try {
            $response = $this->http->request('GET', $url, [], null, 'Fetch SNS signing certificate');
        } catch (Throwable $e) {
            $this->logger->event('Could not fetch SNS certificate', ['error' => $e->getMessage()]);

            return null;
        }

        if (!$response->isSuccess() || !str_contains($response->body, 'BEGIN CERTIFICATE')) {
            $this->logger->event('SNS certificate URL returned something unexpected', [
                'status' => $response->status,
            ]);

            return null;
        }

        $this->cache->put($key, ['pem' => $response->body, 'fetched_at' => time()]);

        return $response->body;
    }
}
