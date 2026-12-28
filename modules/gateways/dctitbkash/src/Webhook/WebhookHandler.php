<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Webhook;

use DCTIT\Bkash\Api\KeyValueStore;
use DCTIT\Bkash\Http\HttpClient;
use DCTIT\Bkash\Payment\PaymentService;
use DCTIT\Bkash\Storage\PaymentRepository;
use DCTIT\Bkash\Support\Logger;
use Throwable;

/**
 * bKash Instant Payment Notification listener.
 *
 * bKash enables webhooks per merchant on request, so this is an accelerator,
 * never a dependency — every payment it settles would also have been caught by
 * the redirect or, failing that, the reconciliation cron. Its value is speed
 * and covering the case where the customer's browser never came back.
 *
 * Notifications cover *all* merchant receipts, including *247#, the bKash app
 * and QR. Anything that does not match a payment we started is acknowledged
 * and ignored.
 */
final class WebhookHandler
{
    public function __construct(
        private readonly SnsVerifier $verifier,
        private readonly PaymentService $payments,
        private readonly PaymentRepository $repository,
        private readonly HttpClient $http,
        private readonly Logger $logger,
    ) {
    }

    public static function make(
        HttpClient $http,
        KeyValueStore $cache,
        PaymentService $payments,
        PaymentRepository $repository,
        Logger $logger
    ): self {
        return new self(new SnsVerifier($http, $cache, $logger), $payments, $repository, $http, $logger);
    }

    /**
     * @return array{status:int, body:string}
     */
    public function handle(string $rawBody): array
    {
        $message = SnsMessage::fromJson($rawBody);

        if ($message === null) {
            $this->logger->event('Webhook received an unparseable body');

            return ['status' => 400, 'body' => 'Bad request'];
        }

        // Everything below this line depends on the message being genuine.
        if (!$this->verifier->verify($message)) {
            return ['status' => 403, 'body' => 'Signature verification failed'];
        }

        if ($message->isSubscriptionConfirmation()) {
            return $this->confirmSubscription($message);
        }

        if ($message->isNotification()) {
            return $this->notification($message);
        }

        $this->logger->event('Webhook ignored message type', ['type' => $message->type()]);

        return ['status' => 200, 'body' => 'OK'];
    }

    /**
     * Complete the SNS handshake by calling SubscribeURL.
     *
     * The URL is re-checked against the trusted hosts even though the message
     * signature already verified: defence against a future change that widens
     * what counts as a valid message.
     */
    private function confirmSubscription(SnsMessage $message): array
    {
        $url = $message->subscribeUrl();

        if (!SnsVerifier::isTrustedSubscribeUrl($url)) {
            $this->logger->event('Webhook subscription refused — untrusted SubscribeURL', ['url' => $url]);

            return ['status' => 403, 'body' => 'Untrusted SubscribeURL'];
        }

        try {
            $response = $this->http->request('GET', $url, [], null, 'Confirm webhook subscription');
            $ok       = $response->isSuccess();
        } catch (Throwable $e) {
            $this->logger->event('Webhook subscription confirmation failed', ['error' => $e->getMessage()]);
            $ok = false;
        }

        $this->logger->transaction([
            'topic'     => $message->get('TopicArn'),
            'confirmed' => $ok,
        ], $ok ? 'Webhook Subscribed' : 'Webhook Subscribe Failed');

        return ['status' => 200, 'body' => 'OK'];
    }

    private function notification(SnsMessage $message): array
    {
        $transaction = $message->transaction();

        $trxId     = (string) ($transaction['trxID'] ?? $transaction['trxId'] ?? '');
        $reference = (string) ($transaction['merchantInvoiceNumber'] ?? '');
        $status    = (string) ($transaction['transactionStatus'] ?? '');

        if (strcasecmp($status, 'Completed') !== 0) {
            return ['status' => 200, 'body' => 'OK'];
        }

        $row = $this->locate($trxId, $reference);

        if ($row === null) {
            // Almost certainly a receipt from *247#, the app or a QR scan —
            // real money, but not a payment this module started.
            $this->logger->event('Webhook notification did not match a known payment', [
                'trx_id'    => $trxId,
                'reference' => $reference,
            ]);

            return ['status' => 200, 'body' => 'OK'];
        }

        try {
            // Query-based: bKash already told us it completed, and there is no
            // customer here to authenticate an execute.
            $result = $this->payments->settle((string) $row->payment_id, false);

            $this->logger->event('Webhook settlement', [
                'payment_id' => $row->payment_id,
                'invoice_id' => $result->invoiceId,
                'state'      => $result->state->value,
            ]);
        } catch (Throwable $e) {
            $this->logger->event('Webhook settlement failed', [
                'payment_id' => $row->payment_id,
                'error'      => $e->getMessage(),
            ]);

            // Still acknowledge: SNS retries on non-2xx, and the cron will
            // pick this up anyway. Retrying here would just duplicate work.
        }

        return ['status' => 200, 'body' => 'OK'];
    }

    /**
     * Map a notification to one of our payments.
     *
     * merchantInvoiceNumber is the reliable key — it is set at create time and
     * survives the customer never returning. trxID only helps once we already
     * know about the transaction, which is the case this webhook exists to
     * cover, so it is the fallback rather than the primary.
     */
    private function locate(string $trxId, string $reference): ?object
    {
        if ($reference !== '') {
            $row = $this->repository->findByMerchantInvoiceNumber($reference);

            if ($row !== null) {
                return $row;
            }
        }

        return $trxId !== '' ? $this->repository->findByTrxId($trxId) : null;
    }
}
