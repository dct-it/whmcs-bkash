<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Tools;

use DCTIT\Bkash\Api\ApiError;
use DCTIT\Bkash\Api\BkashApi;
use DCTIT\Bkash\Api\Dto\AgreementResult;
use DCTIT\Bkash\Api\Dto\CreatePaymentRequest;
use DCTIT\Bkash\Api\Dto\PaymentResult;
use DCTIT\Bkash\Api\Dto\RefundResult;
use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Exception\ApiException;
use LogicException;

/** Records what the services send, and rejects on request. */
final class FakeBkashApi implements BkashApi
{
    public ?CreatePaymentRequest $payment = null;
    public ?string $agreementReference = null;
    public ?string $agreementCallback = null;
    public int $executed = 0;

    /** @var array<string,string> method name => bKash error code */
    public array $reject = [];

    private int $sequence = 0;

    public function version(): ApiVersion
    {
        return ApiVersion::V2;
    }

    public function createPayment(CreatePaymentRequest $request): PaymentResult
    {
        $this->payment = $request;

        return PaymentResult::fromArray([
            'paymentId' => 'PAY' . ++$this->sequence,
            'bkashURL'  => 'https://bkash.test/pay',
            'signature' => 'sig',
        ]);
    }

    public function createAgreement(string $payerReference, string $callbackUrl): AgreementResult
    {
        $this->maybeReject('createAgreement');

        $this->agreementReference = $payerReference;
        $this->agreementCallback  = $callbackUrl;

        $n = ++$this->sequence;

        return AgreementResult::fromArray([
            'paymentId'   => 'AGP' . $n,
            'agreementId' => 'AGR' . $n,
            'bkashURL'    => 'https://bkash.test/agree',
            'signature'   => 'sig',
        ]);
    }

    public function executeAgreement(string $paymentId, ?string $agreementId = null): AgreementResult
    {
        $this->maybeReject('executeAgreement');
        $this->executed++;

        return AgreementResult::fromArray([
            'agreementId'     => $agreementId,
            'agreementStatus' => 'Completed',
            'customerMsisdn'  => '01770618567',
        ]);
    }

    public function cancelAgreement(string $agreementId): AgreementResult
    {
        $this->maybeReject('cancelAgreement');

        return AgreementResult::fromArray(['agreementId' => $agreementId, 'agreementStatus' => 'Cancelled']);
    }

    public function supportsOrganizationBalance(): bool
    {
        return false;
    }

    public function executePayment(string $paymentId, bool $withAgreement = false): PaymentResult
    {
        throw new LogicException('not faked');
    }

    public function queryPayment(string $paymentId): PaymentResult
    {
        throw new LogicException('not faked');
    }

    public function capturePayment(string $paymentId, bool $withAgreement = false): PaymentResult
    {
        throw new LogicException('not faked');
    }

    public function voidPayment(string $paymentId, bool $withAgreement = false): PaymentResult
    {
        throw new LogicException('not faked');
    }

    public function searchTransaction(string $trxId): array
    {
        throw new LogicException('not faked');
    }

    public function refund(string $paymentId, string $trxId, string $amount, string $sku, string $reason): RefundResult
    {
        throw new LogicException('not faked');
    }

    public function refundStatus(string $paymentId, string $trxId): RefundResult
    {
        throw new LogicException('not faked');
    }

    public function queryAgreement(string $agreementId): AgreementResult
    {
        throw new LogicException('not faked');
    }

    public function organizationBalance(): array
    {
        throw new LogicException('not faked');
    }

    private function maybeReject(string $method): void
    {
        if (isset($this->reject[$method])) {
            throw new ApiException(new ApiError($this->reject[$method], 'Rejected by the fake'));
        }
    }
}
