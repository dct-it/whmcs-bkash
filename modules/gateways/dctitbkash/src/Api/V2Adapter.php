<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

use DCTIT\Bkash\Api\Dto\AgreementResult;
use DCTIT\Bkash\Api\Dto\CreatePaymentRequest;
use DCTIT\Bkash\Api\Dto\PaymentResult;
use DCTIT\Bkash\Api\Dto\RefundResult;
use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Http\HttpResponse;

/**
 * Tokenized Checkout V2 — https://tokenized.{sandbox|pay}.bka.sh/v2/tokenized-checkout/
 *
 * Differences from v1 that this class exists to hide:
 *   - `mode` is ignored; the endpoint path selects the behaviour.
 *   - Identifiers are camelCase-with-lowercase-d: paymentId, trxId, agreementId.
 *   - Failures are real HTTP 4xx carrying
 *     {internalCode, externalCode, errorMessageEn, errorMessageBn}.
 *   - Successful responses carry no statusCode/statusMessage at all.
 *   - Refund takes `refundAmount`, not `amount`.
 *
 * All of the above verified against the sandbox; none of it is in the public docs.
 */
final class V2Adapter extends AbstractAdapter
{
    public function version(): ApiVersion
    {
        return ApiVersion::V2;
    }

    protected function interpret(HttpResponse $response): array
    {
        $body = $response->json();

        if (!$response->isSuccess()) {
            $this->fail(ApiError::fromV2($body, $response->status));
        }

        return $body;
    }

    public function createPayment(CreatePaymentRequest $request): PaymentResult
    {
        $body = [
            'payerReference'        => $request->payerReference,
            'callbackURL'           => $request->callbackUrl,
            'amount'                => $request->amount,
            'currency'              => $request->currency,
            'intent'                => $request->intent->value,
            'merchantInvoiceNumber' => $request->merchantInvoiceNumber,
        ];

        if ($request->usesAgreement()) {
            $body['agreementId'] = $request->agreementId;

            return PaymentResult::fromArray(
                $this->call('agreementPayment.create', $body, 'Create Payment (agreement)')
            );
        }

        return PaymentResult::fromArray($this->call('payment.create', $body, 'Create Payment'));
    }

    public function executePayment(string $paymentId, bool $withAgreement = false): PaymentResult
    {
        $key = $withAgreement ? 'agreementPayment.execute' : 'payment.execute';

        return PaymentResult::fromArray(
            $this->call($key, ['paymentId' => $paymentId], 'Execute Payment')
        );
    }

    public function queryPayment(string $paymentId): PaymentResult
    {
        return PaymentResult::fromArray(
            $this->call('payment.query', ['paymentId' => $paymentId], 'Query Payment')
        );
    }

    public function capturePayment(string $paymentId, bool $withAgreement = false): PaymentResult
    {
        $key = $withAgreement ? 'agreementPayment.capture' : 'payment.capture';

        return PaymentResult::fromArray(
            $this->call($key, ['paymentId' => $paymentId], 'Capture Payment')
        );
    }

    public function voidPayment(string $paymentId, bool $withAgreement = false): PaymentResult
    {
        $key = $withAgreement ? 'agreementPayment.void' : 'payment.void';

        return PaymentResult::fromArray(
            $this->call($key, ['paymentId' => $paymentId], 'Void Payment')
        );
    }

    public function searchTransaction(string $trxId): array
    {
        return $this->call('transaction.search', ['trxId' => $trxId], 'Search Transaction');
    }

    public function refund(
        string $paymentId,
        string $trxId,
        string $amount,
        string $sku,
        string $reason
    ): RefundResult {
        // All five keys are mandatory — omitting any one returns
        // {"message": "Invalid request body"} with no further detail.
        return RefundResult::fromArray($this->call('refund.create', [
            'paymentId'    => $paymentId,
            'trxId'        => $trxId,
            'refundAmount' => $amount,
            'sku'          => $sku,
            'reason'       => $reason,
        ], 'Refund'));
    }

    public function refundStatus(string $paymentId, string $trxId): RefundResult
    {
        return RefundResult::fromArray($this->call('refund.status', [
            'paymentId' => $paymentId,
            'trxId'     => $trxId,
        ], 'Refund Status'));
    }

    public function createAgreement(string $payerReference, string $callbackUrl): AgreementResult
    {
        return AgreementResult::fromArray($this->call('agreement.create', [
            'payerReference' => $payerReference,
            'callbackURL'    => $callbackUrl,
        ], 'Create Agreement'));
    }

    public function executeAgreement(string $paymentId, ?string $agreementId = null): AgreementResult
    {
        // Verified against the sandbox: this endpoint keys on agreementId.
        // Sending paymentId — or both — does not work.
        if ($agreementId === null || $agreementId === '') {
            $this->fail(new ApiError(
                code: 'missing_agreement_id',
                messageEn: 'An agreement ID is required to execute an agreement on V2.',
            ));
        }

        return AgreementResult::fromArray(
            $this->call('agreement.execute', ['agreementId' => $agreementId], 'Execute Agreement')
        );
    }

    public function queryAgreement(string $agreementId): AgreementResult
    {
        return AgreementResult::fromArray(
            $this->call('agreement.query', ['agreementId' => $agreementId], 'Query Agreement')
        );
    }

    public function cancelAgreement(string $agreementId): AgreementResult
    {
        return AgreementResult::fromArray(
            $this->call('agreement.cancel', ['agreementId' => $agreementId], 'Cancel Agreement')
        );
    }

    public function organizationBalance(): array
    {
        return $this->call('org.balance', null, 'Organization Balance', 'GET');
    }
}
