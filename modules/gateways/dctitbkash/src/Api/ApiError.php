<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

/**
 * A bKash error, normalised across API generations.
 *
 * V2 returns a real HTTP 4xx with
 *   {internalCode, externalCode, errorMessageEn, errorMessageBn}
 * while v1 returns HTTP 200 carrying
 *   {statusCode, statusMessage}
 * and the JS-facing endpoints sometimes return only {message}. All three land
 * here so callers never have to care which generation produced the failure.
 */
final class ApiError
{
    public function __construct(
        public readonly string $code,
        public readonly string $messageEn,
        public readonly ?string $messageBn = null,
        public readonly ?string $internalCode = null,
        public readonly int $httpStatus = 0,
        public readonly array $raw = [],
    ) {
    }

    public static function fromV2(array $body, int $httpStatus): self
    {
        $code = (string) ($body['externalCode'] ?? $body['statusCode'] ?? (string) $httpStatus);

        // Validation failures and gateway-level rejections carry only `message`.
        $message = $body['errorMessageEn']
            ?? $body['statusMessage']
            ?? $body['message']
            ?? 'Unknown bKash error';

        $bn = $body['errorMessageBn'] ?? null;

        // The sandbox has been observed returning the literal string "bn" as a
        // placeholder; treat anything that short as absent rather than showing
        // it to a customer.
        if (is_string($bn) && strlen(trim($bn)) < 3) {
            $bn = null;
        }

        return new self(
            code: $code,
            messageEn: (string) $message,
            messageBn: $bn,
            internalCode: isset($body['internalCode']) ? (string) $body['internalCode'] : null,
            httpStatus: $httpStatus,
            raw: $body,
        );
    }

    public static function fromV1(array $body, int $httpStatus): self
    {
        $code = (string) ($body['statusCode'] ?? $body['errorCode'] ?? (string) $httpStatus);

        $message = $body['statusMessage']
            ?? $body['errorMessage']
            ?? $body['message']
            ?? 'Unknown bKash error';

        return new self(
            code: $code,
            messageEn: (string) $message,
            messageBn: null,
            internalCode: null,
            httpStatus: $httpStatus,
            raw: $body,
        );
    }

    public static function transport(string $message): self
    {
        return new self(code: 'transport', messageEn: $message, httpStatus: 0);
    }

    /** bKash signals an expired or invalid token differently per generation. */
    public function isAuthFailure(): bool
    {
        return $this->httpStatus === 401
            || in_array($this->code, ['2001', '2065'], true);
    }

    public function toArray(): array
    {
        return [
            'code'          => $this->code,
            'internal_code' => $this->internalCode,
            'message_en'    => $this->messageEn,
            'message_bn'    => $this->messageBn,
            'http_status'   => $this->httpStatus,
        ];
    }
}
