<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Http;

use DCTIT\Bkash\Exception\TransportException;
use DCTIT\Bkash\Support\Logger;
use Throwable;

/**
 * Thin HTTP client over cURL.
 *
 * Deliberately not Guzzle: WHMCS bundles Guzzle but its major version has moved
 * across releases, and binding a redistributable module to whatever happens to
 * be in the host's vendor tree is how you get bug reports you cannot reproduce.
 * cURL is always present on a WHMCS-capable host and its behaviour is stable.
 *
 * Every non-2xx response is returned, never thrown — bKash puts meaningful
 * error bodies behind 4xx and the old module lost all of them by using
 * file_get_contents() without ignore_errors.
 */
final class HttpClient
{
    public function __construct(
        private readonly Logger $logger,
        private readonly int $connectTimeout = 10,
        private readonly int $timeout = 30,
    ) {
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>|null $json
     * @param array<string> $maskKeys Body keys whose values must not reach the log.
     *
     * @throws TransportException when no HTTP response was obtained at all.
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?array $json = null,
        string $logTitle = 'bKash API',
        array $maskKeys = [],
    ): HttpResponse {
        $method  = strtoupper($method);
        $payload = $json === null ? null : json_encode($json, JSON_UNESCAPED_SLASHES);

        $curlHeaders = [];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . $value;
        }

        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('Unable to initialise cURL.');
        }

        $responseHeaders = [];

        curl_setopt_array($handle, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_HTTPHEADER     => $curlHeaders,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);

        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);
        }

        $started = microtime(true);
        $body    = curl_exec($handle);
        $errNo   = curl_errno($handle);
        $errMsg  = curl_error($handle);
        $status  = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        $elapsed = round((microtime(true) - $started) * 1000);

        $logRequest = [
            'method'  => $method,
            'url'     => $url,
            'headers' => $headers,
            'body'    => $json ?? new \stdClass(),
        ];

        if ($errNo !== 0 || $body === false) {
            $this->logger->api($logTitle, $logRequest, [
                'error'      => $errMsg !== '' ? $errMsg : 'cURL error ' . $errNo,
                'elapsed_ms' => $elapsed,
            ], $maskKeys);

            throw new TransportException(
                sprintf('Could not reach bKash (%s).', $errMsg !== '' ? $errMsg : 'cURL error ' . $errNo)
            );
        }

        $response = new HttpResponse($status, (string) $body, $responseHeaders);

        try {
            $decoded = $response->json();
        } catch (Throwable) {
            $decoded = [];
        }

        $this->logger->api($logTitle, $logRequest, [
            'http_status' => $status,
            'elapsed_ms'  => $elapsed,
            'body'        => $decoded !== [] ? $decoded : (string) $body,
        ], $maskKeys);

        return $response;
    }
}
