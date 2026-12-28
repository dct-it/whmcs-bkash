<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Support;

/**
 * Wrapper over the two WHMCS logging facilities.
 *
 *  - logModuleCall()  → Utilities ▸ Logs ▸ Module Log. Every API call.
 *  - logTransaction() → Billing ▸ Gateway Log. Customer-visible outcomes only.
 *
 * The mask list is the important part: WHMCS redacts the values of any key
 * named in the sixth argument to logModuleCall, so secrets never reach the
 * database even with debug logging on.
 */
final class Logger
{
    /** Always redacted, on top of anything a caller adds. */
    private const ALWAYS_MASK = [
        'app_key',
        'app_secret',
        'appKey',
        'appSecret',
        'X-APP-Key',
        'x-app-key',
        'username',
        'password',
        'Authorization',
        'authorization',
        'id_token',
        'refresh_token',
    ];

    public function __construct(
        private readonly string $gatewayName,
        private readonly bool $debug = false,
    ) {
    }

    /**
     * Record one API round trip in the WHMCS module log.
     *
     * @param array<string> $maskKeys
     */
    public function api(string $action, array $request, array $response, array $maskKeys = []): void
    {
        if (!$this->debug || !function_exists('logModuleCall')) {
            return;
        }

        logModuleCall(
            $this->gatewayName,
            $action,
            $request,
            $response,
            '',
            array_values(array_unique(array_merge(self::ALWAYS_MASK, $maskKeys)))
        );
    }

    /**
     * Record a payment outcome in the gateway log. Not gated on debug — these
     * are the entries an admin needs when a customer disputes a charge.
     */
    public function transaction(array $data, string $status): void
    {
        if (!function_exists('logTransaction')) {
            return;
        }

        logTransaction($this->gatewayName, $this->scrub($data), $status);
    }

    /** Note something noteworthy that was not an API call. */
    public function event(string $action, array $context = []): void
    {
        if (!$this->debug || !function_exists('logModuleCall')) {
            return;
        }

        logModuleCall(
            $this->gatewayName,
            $action,
            $context,
            '',
            '',
            self::ALWAYS_MASK
        );
    }

    /** logTransaction has no mask parameter, so scrub by hand. */
    private function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->scrub($value);
                continue;
            }

            if (in_array((string) $key, self::ALWAYS_MASK, true)) {
                $data[$key] = '***';
            }
        }

        return $data;
    }
}
