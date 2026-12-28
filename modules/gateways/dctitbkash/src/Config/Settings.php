<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Config;

use DCTIT\Bkash\Api\Credentials;
use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Enum\Environment;
use DCTIT\Bkash\Enum\Intent;

/**
 * Typed view over the gateway's WHMCS configuration array.
 *
 * WHMCS hands modules a flat array of strings with 'on'/'' for checkboxes and
 * no validation whatsoever; everything that needs a setting goes through here
 * instead of poking at $params directly.
 */
final class Settings
{
    public const GATEWAY = 'dctitbkash';

    public function __construct(private readonly array $params)
    {
    }

    /** Load straight from WHMCS. */
    public static function load(): self
    {
        $params = function_exists('getGatewayVariables')
            ? getGatewayVariables(self::GATEWAY)
            : [];

        return new self(is_array($params) ? $params : []);
    }

    public function raw(): array
    {
        return $this->params;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->params[$key] ?? null;

        return ($value === null || $value === '') ? $default : $value;
    }

    private function bool(string $key): bool
    {
        return !empty($this->params[$key]);
    }

    // ---------------------------------------------------------------- gateway

    public function isActive(): bool
    {
        return !empty($this->params['type']);
    }

    public function displayName(): string
    {
        return (string) $this->get('name', 'bKash');
    }

    public function systemUrl(): string
    {
        return rtrim((string) $this->get('systemurl', ''), '/') . '/';
    }

    public function callbackUrl(): string
    {
        return $this->systemUrl() . 'modules/gateways/callback/' . self::GATEWAY . '.php';
    }

    // ------------------------------------------------------------ credentials

    public function environment(): Environment
    {
        return Environment::fromParams($this->params);
    }

    public function credentials(): Credentials
    {
        if ($this->usingSandboxDefaults()) {
            return Credentials::sandboxDefaults();
        }

        return $this->enteredCredentials();
    }

    private function enteredCredentials(): Credentials
    {
        return new Credentials(
            appKey: trim((string) $this->get('appKey', '')),
            appSecret: trim((string) $this->get('appSecret', '')),
            username: trim((string) $this->get('username', '')),
            password: trim((string) $this->get('password', '')),
        );
    }

    /**
     * Whether bKash's public sandbox credentials are standing in.
     *
     * Only when sandbox mode is on and *every* field is blank. Partially
     * filled credentials are always used as entered — silently mixing a
     * merchant's app key with bKash's username would fail in a way nobody
     * could diagnose. In live mode this is never true, so empty fields fail
     * loudly rather than quietly pointing at a test account.
     */
    public function usingSandboxDefaults(): bool
    {
        if (!$this->environment()->isSandbox()) {
            return false;
        }

        $entered = $this->enteredCredentials();

        return trim($entered->appKey) === ''
            && trim($entered->appSecret) === ''
            && trim($entered->username) === ''
            && trim($entered->password) === '';
    }

    /** Null means auto-detect. */
    public function apiVersion(): ?ApiVersion
    {
        $configured = (string) $this->get('apiVersion', 'auto');

        return $configured === 'auto' ? null : ApiVersion::tryFrom($configured);
    }

    public function intent(): Intent
    {
        return Intent::tryFrom((string) $this->get('intent', 'sale')) ?? Intent::Sale;
    }

    public function debugLogging(): bool
    {
        return $this->bool('debugLogging');
    }

    // -------------------------------------------------------------------- fee

    /**
     * Convenience fee percentage. Zero disables the fee line entirely.
     */
    public function feePercent(): float
    {
        $value = (float) $this->get('feePercent', 0);

        // A negative or absurd fee is a typo, not an instruction.
        if ($value <= 0 || $value >= 100) {
            return 0.0;
        }

        return $value;
    }

    public function feeEnabled(): bool
    {
        return $this->feePercent() > 0;
    }

    /**
     * How the percentage is applied.
     *
     * 'grossup'  — charge enough that the merchant nets the original total
     *              after bKash takes its cut:  base / (1 - r) - base
     * 'simple'   — a plain surcharge:          base * r
     *
     * Gross-up is the default because the field exists to recover bKash's
     * merchant fee, and a plain percentage silently under-recovers it.
     */
    public function feeMode(): string
    {
        return (string) $this->get('feeMode', 'grossup') === 'simple' ? 'simple' : 'grossup';
    }

    public function feeDescription(): string
    {
        return (string) $this->get('feeDescription', 'bKash convenience fee');
    }

    public function feeIsTaxed(): bool
    {
        return $this->bool('feeTaxed');
    }

    // --------------------------------------------------------------- features

    public function agreementsEnabled(): bool
    {
        // On by default; only disabled if the merchant explicitly opts out or
        // their MID turns out not to support agreements.
        return (string) $this->get('agreements', 'on') !== 'off';
    }

    public function reconciliationEnabled(): bool
    {
        return (string) $this->get('reconciliation', 'on') !== 'off';
    }

    /**
     * Minutes an Initiated payment must age before the cron chases it.
     *
     * Purely an efficiency knob — it exists to avoid querying bKash about
     * payments whose callback is still in flight, not for correctness.
     * Racing a callback is safe because settlement is guarded by an atomic
     * claim, so the floor is 1 minute to keep testing bearable.
     */
    public function reconcileAfterMinutes(): int
    {
        return max(1, (int) $this->get('reconcileAfter', 15));
    }

    /** How far back the cron chases a completed-but-uncredited payment. */
    public function reconcileWindowDays(): int
    {
        return max(1, (int) $this->get('reconcileWindow', 7));
    }

    /**
     * How long an unfinished payment stays worth retrying before it is written
     * off as abandoned.
     *
     * bKash authorisations are short-lived, so there is no point executing one
     * hours later — and every retry is an API call. Two hours is generous.
     */
    public function abandonAfterHours(): int
    {
        return max(1, (int) $this->get('abandonAfter', 2));
    }

    public function webhookEnabled(): bool
    {
        return (string) $this->get('webhook', 'on') !== 'off';
    }
}
