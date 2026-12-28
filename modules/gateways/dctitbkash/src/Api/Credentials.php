<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

use DCTIT\Bkash\Exception\ConfigurationException;

final class Credentials
{
    /**
     * bKash's published public sandbox credentials.
     *
     * These are documented by bKash for open testing and only authenticate
     * against tokenized.sandbox.bka.sh, where no real money exists. Used as a
     * fallback so a fresh install can be tested without chasing credentials —
     * never in live mode, where blank fields must fail loudly instead.
     */
    private const SANDBOX_APP_KEY    = '4f6o0cjiki2rfm34kfdadl1eqq';
    private const SANDBOX_APP_SECRET = '2is7hdktrekvrbljjh44ll3d9l1dtjo4pasmjvs5vl5qr3fug4b';
    private const SANDBOX_USERNAME   = 'sandboxTokenizedUser02';
    private const SANDBOX_PASSWORD   = 'sandboxTokenizedUser02@12345';

    public static function sandboxDefaults(): self
    {
        return new self(
            appKey: self::SANDBOX_APP_KEY,
            appSecret: self::SANDBOX_APP_SECRET,
            username: self::SANDBOX_USERNAME,
            password: self::SANDBOX_PASSWORD,
        );
    }

    public function __construct(
        public readonly string $appKey,
        public readonly string $appSecret,
        public readonly string $username,
        public readonly string $password,
    ) {
    }

    public function assertComplete(): void
    {
        $missing = [];

        foreach (['appKey' => 'App Key', 'appSecret' => 'App Secret', 'username' => 'Username', 'password' => 'Password'] as $prop => $label) {
            if (trim($this->{$prop}) === '') {
                $missing[] = $label;
            }
        }

        if ($missing !== []) {
            throw new ConfigurationException(
                'bKash credentials incomplete — missing: ' . implode(', ', $missing) . '.'
            );
        }
    }

    public function isComplete(): bool
    {
        return trim($this->appKey) !== ''
            && trim($this->appSecret) !== ''
            && trim($this->username) !== ''
            && trim($this->password) !== '';
    }

    /** Stable identity for cache keys. Never includes the secret itself. */
    public function fingerprint(): string
    {
        return substr(hash('sha256', $this->appKey . '|' . $this->username), 0, 16);
    }
}
