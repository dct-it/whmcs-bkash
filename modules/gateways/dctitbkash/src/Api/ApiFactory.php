<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Enum\Environment;
use DCTIT\Bkash\Http\HttpClient;
use DCTIT\Bkash\Support\Logger;

/**
 * Builds a ready-to-use BkashApi for a given environment and credential set.
 *
 * Kept free of WHMCS types so the whole API layer can be exercised offline
 * (see tools/sandbox-check.php).
 */
final class ApiFactory
{
    public function __construct(
        private readonly HttpClient $http,
        private readonly KeyValueStore $store,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param ApiVersion|null $version Null means auto-detect.
     */
    public function make(
        Credentials $credentials,
        Environment $environment,
        ?ApiVersion $version = null
    ): BkashApi {
        $version ??= (new VersionDetector(
            $this->http,
            $credentials,
            $environment,
            $this->store,
            $this->logger
        ))->detect();

        $endpoints = new Endpoints($version, $environment);

        $tokens = new TokenManager(
            $this->http,
            $endpoints,
            $credentials,
            $this->store,
            $this->logger,
            $version
        );

        return $version === ApiVersion::V2
            ? new V2Adapter($this->http, $endpoints, $credentials, $tokens, $this->logger)
            : new V1Adapter($this->http, $endpoints, $credentials, $tokens, $this->logger);
    }
}
