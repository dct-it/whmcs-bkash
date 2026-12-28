<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

use DCTIT\Bkash\Api\Dto\AgreementResult;
use DCTIT\Bkash\Api\Dto\CreatePaymentRequest;
use DCTIT\Bkash\Api\Dto\PaymentResult;
use DCTIT\Bkash\Api\Dto\RefundResult;
use DCTIT\Bkash\Enum\ApiVersion;
use DCTIT\Bkash\Exception\ApiException;
use DCTIT\Bkash\Exception\TransportException;

/**
 * Version-neutral bKash Tokenized Checkout contract.
 *
 * Implementations normalise away the differences between API generations:
 * field casing, the `mode` field, and whether failures arrive as HTTP 4xx or
 * as HTTP 200 with a status code in the body. Everything above this interface
 * works in terms of DTOs and exceptions only.
 *
 * All methods throw ApiException on a bKash-side rejection and
 * TransportException when no response was obtained at all.
 */
interface BkashApi
{
    public function version(): ApiVersion;

    /**
     * @throws ApiException
     * @throws TransportException
     */
    public function createPayment(CreatePaymentRequest $request): PaymentResult;

    /**
     * Confirm a payment the customer has authenticated.
     *
     * @throws ApiException
     * @throws TransportException
     */
    public function executePayment(string $paymentId, bool $withAgreement = false): PaymentResult;

    /**
     * Authoritative payment state, straight from bKash. The only safe way to
     * resolve an execute that timed out.
     *
     * @throws ApiException
     * @throws TransportException
     */
    public function queryPayment(string $paymentId): PaymentResult;

    /**
     * Capture a previously authorised payment (intent = authorization).
     *
     * @throws ApiException
     * @throws TransportException
     */
    public function capturePayment(string $paymentId, bool $withAgreement = false): PaymentResult;

    /**
     * Release a previously authorised payment without charging.
     *
     * @throws ApiException
     * @throws TransportException
     */
    public function voidPayment(string $paymentId, bool $withAgreement = false): PaymentResult;

    /**
     * @throws ApiException
     * @throws TransportException
     */
    public function searchTransaction(string $trxId): array;

    /**
     * @throws ApiException
     * @throws TransportException
     */
    public function refund(
        string $paymentId,
        string $trxId,
        string $amount,
        string $sku,
        string $reason
    ): RefundResult;

    /**
     * @throws ApiException
     * @throws TransportException
     */
    public function refundStatus(string $paymentId, string $trxId): RefundResult;

    /**
     * Begin the one-time tokenisation handshake.
     *
     * @throws ApiException
     * @throws TransportException
     */
    public function createAgreement(string $payerReference, string $callbackUrl): AgreementResult;

    /**
     * Complete the tokenisation handshake.
     *
     * Both identifiers are required because the generations disagree about
     * which one executes an agreement: V2's agreement/execute takes
     * `agreementId` (passing `paymentId` returns "Invalid request body"),
     * while v1 shares the payment execute endpoint and takes `paymentID`.
     *
     * @throws ApiException
     * @throws TransportException
     */
    public function executeAgreement(string $paymentId, ?string $agreementId = null): AgreementResult;

    /**
     * @throws ApiException
     * @throws TransportException
     */
    public function queryAgreement(string $agreementId): AgreementResult;

    /**
     * @throws ApiException
     * @throws TransportException
     */
    public function cancelAgreement(string $agreementId): AgreementResult;

    /** Whether this generation exposes merchant balance on the tokenized product. */
    public function supportsOrganizationBalance(): bool;

    /**
     * @throws ApiException
     * @throws TransportException
     */
    public function organizationBalance(): array;
}
