<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

use DCTIT\Bkash\Api\Dto\AgreementResult;
use DCTIT\Bkash\Api\Dto\CreatePaymentRequest;
use DCTIT\Bkash\Api\Dto\PaymentResult;
use DCTIT\Bkash\Api\Dto\RefundResult;
use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Exception\ApiException;
use DCTIT\Bkash\Http\HttpResponse;

/**
 * Tokenized Checkout v1.2.0-beta — the legacy generation.
 *
 * Kept because merchant accounts are provisioned per-MID and not every
 * merchant installing this module will have V2 enabled yet.
 *
 * `mode` selects behaviour on the single `create` endpoint. Verified values:
 *   0000  create agreement
 *   0001  payment against an existing agreementID
 *   0011  one-off payment, no agreement
 * (0100 is a V2-only convention and is rejected here with 2063.)
 */
final class V1Adapter extends AbstractAdapter
{
    private const MODE_AGREEMENT         = '0000';
    private const MODE_PAYMENT_AGREEMENT = '0001';
    private const MODE_PAYMENT_ONLY      = '0011';

    public function version(): ApiVersion
    {
        return ApiVersion::V1;
    }

    /**
     * v1 answers HTTP 200 even for rejections, putting the real outcome in
     * `statusCode`. Anything other than 0000 is a failure.
     */
    protected function interpret(HttpResponse $response): array
    {
        $body = $response->json();

        if (!$response->isSuccess()) {
            $this->fail(ApiError::fromV1($body, $response->status));
        }

        if (isset($body['statusCode']) && (string) $body['statusCode'] !== '0000') {
            $this->fail(ApiError::fromV1($body, $response->status));
        }

        // Some v1 endpoints omit statusCode on success but include errorCode
        // on failure; treat a lone errorCode as fatal too.
        if (!isset($body['statusCode']) && isset($body['errorCode'])) {
            $this->fail(ApiError::fromV1($body, $response->status));
        }

        return $body;
    }

    public function createPayment(CreatePaymentRequest $request): PaymentResult
    {
        $body = [
            'mode'                  => $request->usesAgreement()
                ? self::MODE_PAYMENT_AGREEMENT
                : self::MODE_PAYMENT_ONLY,
            'payerReference'        => $request->payerReference,
            'callbackURL'           => $request->callbackUrl,
            'amount'                => $request->amount,
            'currency'              => $request->currency,
            'intent'                => $request->intent->value,
            'merchantInvoiceNumber' => $request->merchantInvoiceNumber,
        ];

        if ($request->usesAgreement()) {
            $body['agreementID'] = $request->agreementId;
        }

        return PaymentResult::fromArray($this->call('payment.create', $body, 'Create Payment'));
    }

    public function executePayment(string $paymentId, bool $withAgreement = false): PaymentResult
    {
        // v1 has one execute path regardless of agreement usage.
        return PaymentResult::fromArray(
            $this->call('payment.execute', ['paymentID' => $paymentId], 'Execute Payment')
        );
    }

    public function queryPayment(string $paymentId): PaymentResult
    {
        return PaymentResult::fromArray(
            $this->call('payment.query', ['paymentID' => $paymentId], 'Query Payment')
        );
    }

    public function capturePayment(string $paymentId, bool $withAgreement = false): PaymentResult
    {
        return PaymentResult::fromArray(
            $this->call('payment.capture', ['paymentID' => $paymentId], 'Capture Payment')
        );
    }

    public function voidPayment(string $paymentId, bool $withAgreement = false): PaymentResult
    {
        return PaymentResult::fromArray(
            $this->call('payment.void', ['paymentID' => $paymentId], 'Void Payment')
        );
    }

    public function searchTransaction(string $trxId): array
    {
        return $this->call('transaction.search', ['trxID' => $trxId], 'Search Transaction');
    }

    public function refund(
        string $paymentId,
        string $trxId,
        string $amount,
        string $sku,
        string $reason
    ): RefundResult {
        return RefundResult::fromArray($this->call('refund.create', [
            'paymentID' => $paymentId,
            'trxID'     => $trxId,
            'amount'    => $amount,
            'sku'       => $sku,
            'reason'    => $reason,
        ], 'Refund'));
    }

    public function refundStatus(string $paymentId, string $trxId): RefundResult
    {
        // Same endpoint as refund; omitting `amount` makes it a status query.
        return RefundResult::fromArray($this->call('refund.status', [
            'paymentID' => $paymentId,
            'trxID'     => $trxId,
        ], 'Refund Status'));
    }

    public function createAgreement(string $payerReference, string $callbackUrl): AgreementResult
    {
        return AgreementResult::fromArray($this->call('agreement.create', [
            'mode'           => self::MODE_AGREEMENT,
            'payerReference' => $payerReference,
            'callbackURL'    => $callbackUrl,
        ], 'Create Agreement'));
    }

    public function executeAgreement(string $paymentId, ?string $agreementId = null): AgreementResult
    {
        // v1 has no agreement id until this call returns one, so it keys on
        // the payment id and shares the payment execute endpoint.
        return AgreementResult::fromArray(
            $this->call('agreement.execute', ['paymentID' => $paymentId], 'Execute Agreement')
        );
    }

    public function queryAgreement(string $agreementId): AgreementResult
    {
        return AgreementResult::fromArray(
            $this->call('agreement.query', ['agreementID' => $agreementId], 'Query Agreement')
        );
    }

    public function cancelAgreement(string $agreementId): AgreementResult
    {
        return AgreementResult::fromArray(
            $this->call('agreement.cancel', ['agreementID' => $agreementId], 'Cancel Agreement')
        );
    }

    public function organizationBalance(): array
    {
        throw new ApiException(ApiError::fromV1(
            ['statusMessage' => 'Organisation balance is not available on the tokenized product in v1.2.0-beta.'],
            0
        ));
    }
}
