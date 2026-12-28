<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

use DCTIT\Bkash\Api\Dto\TokenSet;
use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Exception\ApiException;
use DCTIT\Bkash\Exception\TokenException;
use DCTIT\Bkash\Http\HttpClient;
use DCTIT\Bkash\Support\Logger;

/**
 * Grants, caches and refreshes the bKash id_token.
 *
 * The old module called token/grant before *every* API request, which bKash
 * rate-limits. Tokens live an hour; this caches for that hour, refreshes with
 * the refresh_token when possible, and re-grants only as a fallback.
 */
final class TokenManager
{
    private ?TokenSet $memo = null;

    public function __construct(
        private readonly HttpClient $http,
        private readonly Endpoints $endpoints,
        private readonly Credentials $credentials,
        private readonly KeyValueStore $store,
        private readonly Logger $logger,
        private readonly ApiVersion $version,
    ) {
    }

    /** Cache key is scoped to credentials + version so switching either is clean. */
    private function cacheKey(): string
    {
        return sprintf('token:%s:%s', $this->version->value, $this->credentials->fingerprint());
    }

    public function token(): string
    {
        if ($this->memo !== null && $this->memo->isUsable()) {
            return $this->memo->idToken;
        }

        $stored = TokenSet::fromStorage($this->store->get($this->cacheKey()) ?? []);

        if ($stored !== null && $stored->isUsable()) {
            $this->memo = $stored;

            return $stored->idToken;
        }

        // An expired token may still carry a usable refresh_token.
        if ($stored !== null && $stored->refreshToken !== null) {
            try {
                return $this->persist($this->refresh($stored->refreshToken))->idToken;
            } catch (ApiException $e) {
                $this->logger->event('Token refresh failed, re-granting', ['reason' => $e->getMessage()]);
            }
        }

        return $this->persist($this->grant())->idToken;
    }

    /** Drop the cached token and obtain a new one. Called after a 401. */
    public function forceRefresh(): string
    {
        $this->memo = null;
        $this->store->forget($this->cacheKey());

        return $this->persist($this->grant())->idToken;
    }

    private function persist(TokenSet $set): TokenSet
    {
        $this->memo = $set;
        $this->store->put($this->cacheKey(), $set->toArray());

        return $set;
    }

    private function grant(): TokenSet
    {
        $this->credentials->assertComplete();

        $response = $this->http->request(
            'POST',
            $this->endpoints->url('token.grant'),
            [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
                'username'     => $this->credentials->username,
                'password'     => $this->credentials->password,
            ],
            [
                'app_key'    => $this->credentials->appKey,
                'app_secret' => $this->credentials->appSecret,
            ],
            'Grant Token',
        );

        return $this->interpretToken($response->status, $response->json());
    }

    private function refresh(string $refreshToken): TokenSet
    {
        $response = $this->http->request(
            'POST',
            $this->endpoints->url('token.refresh'),
            [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
                'username'     => $this->credentials->username,
                'password'     => $this->credentials->password,
            ],
            [
                'app_key'       => $this->credentials->appKey,
                'app_secret'    => $this->credentials->appSecret,
                'refresh_token' => $refreshToken,
            ],
            'Refresh Token',
        );

        return $this->interpretToken($response->status, $response->json());
    }

    private function interpretToken(int $status, array $body): TokenSet
    {
        $failed = $status < 200 || $status >= 300;

        // v1 reports failure as HTTP 200 with a non-zero statusCode.
        if (!$failed && isset($body['statusCode']) && (string) $body['statusCode'] !== '0000') {
            $failed = true;
        }

        if ($failed || empty($body['id_token'])) {
            throw new TokenException(
                $this->version === ApiVersion::V2
                    ? ApiError::fromV2($body, $status)
                    : ApiError::fromV1($body, $status)
            );
        }

        return TokenSet::fromArray($body);
    }
}
