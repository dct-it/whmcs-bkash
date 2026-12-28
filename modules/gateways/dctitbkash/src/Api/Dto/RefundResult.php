<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api\Dto;

final class RefundResult
{
    public function __construct(
        public readonly ?string $refundTrxId = null,
        public readonly ?string $originalTrxId = null,
        public readonly ?string $amount = null,
        public readonly ?string $charge = null,
        public readonly ?string $currency = null,
        public readonly ?string $completedTime = null,
        public readonly ?string $transactionStatus = null,
        public readonly array $raw = [],
    ) {
    }

    /** @param array<string,mixed> $body */
    public static function fromArray(array $body): self
    {
        $str = static fn (mixed $v): ?string => ($v === null || $v === '') ? null : (string) $v;

        return new self(
            refundTrxId: $str($body['refundTrxId'] ?? $body['refundTrxID'] ?? null),
            originalTrxId: $str($body['originalTrxId'] ?? $body['originalTrxID'] ?? $body['trxId'] ?? $body['trxID'] ?? null),
            amount: $str($body['amount'] ?? null),
            charge: $str($body['charge'] ?? null),
            currency: $str($body['currency'] ?? null),
            completedTime: $str($body['completedTime'] ?? $body['refundTime'] ?? null),
            transactionStatus: $str($body['transactionStatus'] ?? null),
            raw: $body,
        );
    }

    /**
     * bKash refunds can settle asynchronously, so a missing status with a
     * refund trx id still counts as accepted.
     */
    public function isCompleted(): bool
    {
        if ($this->transactionStatus !== null) {
            return strcasecmp($this->transactionStatus, 'Completed') === 0;
        }

        return $this->refundTrxId !== null;
    }
}
