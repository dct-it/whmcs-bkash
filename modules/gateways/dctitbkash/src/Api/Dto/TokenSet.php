<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api\Dto;

final class TokenSet
{
    public function __construct(
        public readonly string $idToken,
        public readonly ?string $refreshToken,
        public readonly int $expiresAt,
    ) {
    }

    /** @param array<string,mixed> $body */
    public static function fromArray(array $body, ?int $now = null): self
    {
        $now       = $now ?? time();
        $expiresIn = (int) ($body['expires_in'] ?? 3600);

        return new self(
            idToken: (string) ($body['id_token'] ?? ''),
            refreshToken: isset($body['refresh_token']) ? (string) $body['refresh_token'] : null,
            expiresAt: $now + $expiresIn,
        );
    }

    /** Treat a token as expired slightly early so it cannot die mid-flight. */
    public function isExpired(int $skewSeconds = 120): bool
    {
        return ($this->expiresAt - $skewSeconds) <= time();
    }

    public function isUsable(): bool
    {
        return $this->idToken !== '' && !$this->isExpired();
    }

    public function toArray(): array
    {
        return [
            'id_token'      => $this->idToken,
            'refresh_token' => $this->refreshToken,
            'expires_at'    => $this->expiresAt,
        ];
    }

    public static function fromStorage(array $data): ?self
    {
        if (empty($data['id_token'])) {
            return null;
        }

        return new self(
            idToken: (string) $data['id_token'],
            refreshToken: isset($data['refresh_token']) ? (string) $data['refresh_token'] : null,
            expiresAt: (int) ($data['expires_at'] ?? 0),
        );
    }
}
