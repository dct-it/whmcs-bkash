<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Enum\Environment;
use DCTIT\Bkash\Http\HttpClient;
use DCTIT\Bkash\Support\Logger;
use Throwable;

/**
 * Works out which API generation a merchant's credentials are provisioned for.
 *
 * bKash enables V2 per-MID, so a redistributable module cannot assume either
 * generation. Detection is a single grant-token call against V2 with a fall
 * back to v1, cached so it costs nothing on the hot path.
 */
final class VersionDetector
{
    private const CACHE_TTL = 86400;

    public function __construct(
        private readonly HttpClient $http,
        private readonly Credentials $credentials,
        private readonly Environment $environment,
        private readonly KeyValueStore $store,
        private readonly Logger $logger,
    ) {
    }

    private function cacheKey(): string
    {
        return sprintf(
            'apiversion:%s:%s',
            $this->environment->value,
            $this->credentials->fingerprint()
        );
    }

    public function detect(bool $force = false): ApiVersion
    {
        if (!$force) {
            $cached = $this->store->get($this->cacheKey());

            if (is_array($cached)
                && isset($cached['version'], $cached['checked_at'])
                && (time() - (int) $cached['checked_at']) < self::CACHE_TTL
            ) {
                $version = ApiVersion::tryFrom((string) $cached['version']);

                if ($version !== null) {
                    return $version;
                }
            }
        }

        $version = $this->probe();

        $this->store->put($this->cacheKey(), [
            'version'    => $version->value,
            'checked_at' => time(),
        ]);

        return $version;
    }

    /** Clear the cache — call when credentials or environment change. */
    public function forget(): void
    {
        $this->store->forget($this->cacheKey());
    }

    private function probe(): ApiVersion
    {
        foreach ([ApiVersion::V2, ApiVersion::V1] as $version) {
            if ($this->canGrant($version)) {
                $this->logger->event('API version detected', ['version' => $version->value]);

                return $version;
            }
        }

        // Nothing answered. Assume V2 and let the real call surface the error
        // with a useful message rather than guessing wrong twice.
        $this->logger->event('API version detection inconclusive, defaulting to V2');

        return ApiVersion::V2;
    }

    private function canGrant(ApiVersion $version): bool
    {
        try {
            $response = $this->http->request(
                'POST',
                Endpoints::grantTokenUrl($version, $this->environment),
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
                'Detect API version (' . $version->value . ')',
            );
        } catch (Throwable) {
            return false;
        }

        return $response->isSuccess() && !empty($response->json()['id_token']);
    }
}
