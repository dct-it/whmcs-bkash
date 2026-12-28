<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Agreement;

use DCTIT\Bkash\Api\BkashApi;
use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Exception\AgreementExistsException;
use DCTIT\Bkash\Exception\ApiException;
use DCTIT\Bkash\Exception\ConfigurationException;
use DCTIT\Bkash\Storage\AgreementRepository;
use DCTIT\Bkash\Support\Lang;
use DCTIT\Bkash\Support\Logger;
use DCTIT\Bkash\Support\Nonce;
use DCTIT\Bkash\Support\PayerReference;
use Throwable;

/**
 * Saved bKash wallets.
 *
 * An agreement is a one-time consent that binds a customer's wallet to this
 * merchant. Afterwards they pay with only a PIN — no number, no OTP.
 *
 * It is NOT authorisation to charge unattended. Every payment still needs the
 * customer present to enter a PIN, which is why WHMCS auto-billing cannot use
 * this. See README.
 */
final class AgreementService
{
    public const STATUS_INITIATED = 'initiated';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_FAILED    = 'failed';

    /** bKash: "An agreement already exists between payer and merchant". */
    private const CODE_EXISTS = '2050';

    public function __construct(
        private readonly Settings $settings,
        private readonly BkashApi $api,
        private readonly AgreementRepository $agreements,
        private readonly Logger $logger,
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->agreementsEnabled();
    }

    /** @return array<int,object> */
    public function activeFor(int $clientId): array
    {
        if (!$this->enabled() || $clientId <= 0) {
            return [];
        }

        try {
            return $this->agreements->activeForClient($clientId);
        } catch (Throwable) {
            // Table missing or unreadable — degrade to "no saved wallets"
            // rather than blocking checkout.
            return [];
        }
    }

    /**
     * An agreement id is only usable if it belongs to this client and is
     * active. Never trust one straight from a form post.
     *
     * Returns the row, because paying needs the reference stored with it.
     */
    public function resolveOwned(int $clientId, string $agreementId): ?object
    {
        if ($agreementId === '' || !$this->enabled()) {
            return null;
        }

        $row = $this->agreements->findByAgreementId($agreementId);

        if ($row === null
            || (int) $row->client_id !== $clientId
            || $row->status !== self::STATUS_ACTIVE
        ) {
            return null;
        }

        return $row;
    }

    /**
     * Begin the tokenisation handshake; returns the bKash URL to send the
     * customer to.
     *
     * One saved wallet per customer: a person can only hold one bKash account.
     *
     * @throws AgreementExistsException|ConfigurationException|ApiException
     */
    public function start(int $clientId, int $returnInvoiceId = 0): string
    {
        if (!$this->enabled()) {
            throw new ConfigurationException(Lang::get('gateway_unavailable'));
        }

        if ($this->activeFor($clientId) !== []) {
            throw new AgreementExistsException('agreement_exists');
        }

        $nonce     = Nonce::generate();
        $reference = PayerReference::for($clientId);

        try {
            $result = $this->api->createAgreement($reference, $this->callbackUrl($nonce, $returnInvoiceId));
        } catch (ApiException $e) {
            throw $e->code() === self::CODE_EXISTS
                ? new AgreementExistsException('agreement_exists_bkash')
                : $e;
        }

        if ($result->bkashUrl === null) {
            throw new ConfigurationException(Lang::get('gateway_unavailable'));
        }

        $this->agreements->create([
            // V2 issues the agreement id up front; v1 only at execute, so this
            // is nullable and backfilled in complete().
            'agreement_id'    => $result->agreementId ?? ('pending:' . $nonce),
            'client_id'       => $clientId,
            'payer_reference' => $reference,
            'payment_id'      => $result->paymentId,
            'signature'       => $result->signature,
            'nonce'           => $nonce,
            'status'          => self::STATUS_INITIATED,
            'api_version'     => $this->api->version()->value,
            'raw'             => json_encode($result->raw, JSON_UNESCAPED_SLASHES),
        ]);

        return $result->bkashUrl;
    }

    /**
     * Find the pending agreement a callback refers to.
     *
     * bKash identifies it differently per generation: V2 returns `agreementId`
     * in the callback URL, v1 returns `paymentID` (its agreement id does not
     * exist until execute). Both are looked up here.
     */
    public function locate(string $agreementId, string $paymentId): ?object
    {
        if ($agreementId !== '') {
            $row = $this->agreements->findByAgreementId($agreementId);

            if ($row !== null) {
                return $row;
            }
        }

        return $paymentId !== '' ? $this->agreements->findByPaymentId($paymentId) : null;
    }

    /**
     * Finish the handshake. Idempotent.
     *
     * @return string Message key describing the outcome
     */
    public function complete(object $row): string
    {
        if ($row->status === self::STATUS_ACTIVE) {
            return 'agreement_saved';
        }

        // start() checks this too, but the customer may have begun twice, in
        // two tabs, before finishing either.
        if ($this->activeFor((int) $row->client_id) !== []) {
            $this->fail($row, 'Another wallet was saved in the meantime');

            return 'agreement_exists';
        }

        // V2 keys agreement execution on agreementId (issued at create time);
        // v1 has none yet and keys on paymentId. Pass both, let the adapter
        // pick. A 'pending:' value is the placeholder we store for v1.
        $agreementId = (string) $row->agreement_id;
        $agreementId = str_starts_with($agreementId, 'pending:') ? null : $agreementId;

        try {
            $result = $this->api->executeAgreement((string) $row->payment_id, $agreementId);
        } catch (Throwable $e) {
            $this->fail($row, $e->getMessage());

            return $e instanceof ApiException && $e->code() === self::CODE_EXISTS
                ? 'agreement_exists_bkash'
                : 'agreement_failed';
        }

        if (!$result->isActive()) {
            $this->fail($row, 'Agreement status: ' . (string) $result->agreementStatus);

            return 'agreement_failed';
        }

        $agreementId = $result->agreementId ?? (string) $row->agreement_id;

        $this->agreements->updateByPaymentId((string) $row->payment_id, [
            'agreement_id'    => $agreementId,
            'customer_msisdn' => $result->customerMsisdn,
            'status'          => self::STATUS_ACTIVE,
            'raw'             => json_encode($result->raw, JSON_UNESCAPED_SLASHES),
        ]);

        $this->logger->event('Agreement activated', [
            'client_id'    => $row->client_id,
            'agreement_id' => $agreementId,
        ]);

        return 'agreement_saved';
    }

    /**
     * Forget a saved wallet.
     *
     * The local row is removed even if bKash rejects the cancellation —
     * otherwise a customer could be stuck looking at a wallet they cannot get
     * rid of. bKash's own record expiring is not our problem to solve.
     */
    public function cancel(int $clientId, string $agreementId): bool
    {
        $owned = $this->resolveOwned($clientId, $agreementId);

        if ($owned === null) {
            return false;
        }

        $owned = (string) $owned->agreement_id;

        try {
            $this->api->cancelAgreement($owned);
        } catch (Throwable $e) {
            $this->logger->event('Agreement cancel rejected by bKash, removing locally', [
                'agreement_id' => $owned,
                'error'        => $e->getMessage(),
            ]);
        }

        $this->agreements->delete($owned);

        return true;
    }

    private function fail(object $row, string $reason): void
    {
        $this->agreements->updateByPaymentId((string) $row->payment_id, [
            'status' => self::STATUS_FAILED,
        ]);

        $this->logger->event('Agreement not completed', [
            'client_id'  => $row->client_id,
            'payment_id' => $row->payment_id,
            'reason'     => $reason,
        ]);
    }

    public function callbackUrl(string $nonce, int $invoiceId = 0): string
    {
        return $this->settings->callbackUrl() . '?' . http_build_query([
            'ag'  => 1,
            'n'   => $nonce,
            'inv' => $invoiceId,
        ]);
    }
}
