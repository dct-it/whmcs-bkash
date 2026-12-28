<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Exception\ApiException;
use DCTIT\Bkash\Http\HttpClient;
use DCTIT\Bkash\Http\HttpResponse;
use DCTIT\Bkash\Support\Logger;

/**
 * Shared plumbing for the version adapters: authenticated requests, one
 * transparent retry on token expiry, and error normalisation.
 */
abstract class AbstractAdapter implements BkashApi
{
    public function __construct(
        protected readonly HttpClient $http,
        protected readonly Endpoints $endpoints,
        protected readonly Credentials $credentials,
        protected readonly TokenManager $tokens,
        protected readonly Logger $logger,
    ) {
    }

    abstract public function version(): ApiVersion;

    /** Turn a raw response into a decoded body, or throw. */
    abstract protected function interpret(HttpResponse $response): array;

    public function supportsOrganizationBalance(): bool
    {
        return $this->endpoints->supports('org.balance');
    }

    /**
     * Authenticated call to a logical endpoint.
     *
     * A 401 means the cached token died early (bKash can invalidate before the
     * advertised expiry). Re-grant once and retry rather than failing a payment
     * the customer already authenticated.
     */
    protected function call(string $endpointKey, ?array $body, string $title, string $method = 'POST'): array
    {
        $url = $this->endpoints->url($endpointKey);

        $response = $this->http->request($method, $url, $this->headers($this->tokens->token()), $body, $title);

        if ($response->status === 401) {
            $this->logger->event('Token rejected, re-granting', ['endpoint' => $endpointKey]);

            $response = $this->http->request(
                $method,
                $url,
                $this->headers($this->tokens->forceRefresh()),
                $body,
                $title . ' (retry)'
            );
        }

        return $this->interpret($response);
    }

    /** @return array<string,string> */
    protected function headers(string $token): array
    {
        return [
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
            'Authorization' => $token,
            'X-APP-Key'     => $this->credentials->appKey,
        ];
    }

    protected function fail(ApiError $error): never
    {
        throw new ApiException($error);
    }
}
