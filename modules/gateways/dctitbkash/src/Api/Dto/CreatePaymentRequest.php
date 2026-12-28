<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api\Dto;

use DCTIT\Bkash\Enum\Intent;

/**
 * Version-neutral create-payment input.
 *
 * Note there is no `mode` here. In V2 mode is ignored entirely (the endpoint
 * path decides), and in v1 it is derived from whether $agreementId is set.
 * Leaking it into the public contract would only invite callers to set it
 * wrongly — V1Adapter fills it in.
 */
final class CreatePaymentRequest
{
    public function __construct(
        public readonly string $amount,
        public readonly string $merchantInvoiceNumber,
        public readonly string $callbackUrl,
        public readonly string $payerReference,
        public readonly Intent $intent = Intent::Sale,
        public readonly string $currency = 'BDT',
        public readonly ?string $agreementId = null,
    ) {
    }

    public function usesAgreement(): bool
    {
        return $this->agreementId !== null && $this->agreementId !== '';
    }
}
