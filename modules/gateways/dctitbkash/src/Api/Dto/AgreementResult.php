<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api\Dto;

final class AgreementResult
{
    public function __construct(
        public readonly ?string $agreementId = null,
        public readonly ?string $paymentId = null,
        public readonly ?string $bkashUrl = null,
        public readonly ?string $signature = null,
        public readonly ?string $agreementStatus = null,
        public readonly ?string $payerReference = null,
        public readonly ?string $customerMsisdn = null,
        public readonly array $raw = [],
    ) {
    }

    /** @param array<string,mixed> $body */
    public static function fromArray(array $body): self
    {
        $str = static fn (mixed $v): ?string => ($v === null || $v === '') ? null : (string) $v;

        return new self(
            agreementId: $str($body['agreementId'] ?? $body['agreementID'] ?? null),
            paymentId: $str($body['paymentId'] ?? $body['paymentID'] ?? null),
            bkashUrl: $str($body['bkashURL'] ?? null),
            // v1 omits the top-level signature; PaymentResult::signature()
            // recovers it from the callback URLs. Same payload shape here.
            signature: PaymentResult::signature($body),
            agreementStatus: $str($body['agreementStatus'] ?? null),
            payerReference: $str($body['payerReference'] ?? null),
            customerMsisdn: $str($body['customerMsisdn'] ?? null),
            raw: $body,
        );
    }

    public function isCompleted(): bool
    {
        return strcasecmp((string) $this->agreementStatus, 'Completed') === 0;
    }

    public function isActive(): bool
    {
        return $this->isCompleted() || strcasecmp((string) $this->agreementStatus, 'Active') === 0;
    }
}
