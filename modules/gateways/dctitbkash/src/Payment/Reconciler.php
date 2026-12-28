<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Payment;

use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Enum\PaymentState;
use DCTIT\Bkash\Storage\PaymentRepository;
use DCTIT\Bkash\Support\Logger;
use Throwable;

/**
 * Catches payments the redirect never reported.
 *
 * This is not a nicety. bKash's tokenized product has no guaranteed
 * server-to-server callback — the browser redirect is the only notification,
 * and webhooks are opt-in per merchant. A customer who pays and then closes
 * their laptop, loses signal, or gets a dropped session cookie leaves money
 * received by the merchant and an invoice that still says unpaid.
 *
 * Runs from the WHMCS cron. Settlement goes through PaymentService::settle()
 * exactly as the redirect does, so there is one code path, one set of guards
 * and one audit trail regardless of what triggered it.
 */
final class Reconciler
{
    public function __construct(
        private readonly Settings $settings,
        private readonly PaymentService $payments,
        private readonly PaymentRepository $repository,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @return array{checked:int, settled:int, failed:int, pending:int, abandoned:int, errors:int, stranded:int}
     */
    public function run(int $limit = 25): array
    {
        $stats = [
            'checked'   => 0,
            'settled'   => 0,
            'failed'    => 0,
            'pending'   => 0,
            'abandoned' => 0,
            'errors'    => 0,
            'stranded'  => 0,
        ];

        if (!$this->settings->reconciliationEnabled()) {
            return $stats;
        }

        $candidates = $this->repository->pendingForReconciliation(
            $this->settings->reconcileAfterMinutes(),
            $this->settings->abandonAfterHours(),
            $this->settings->reconcileWindowDays(),
            $limit
        );

        foreach ($candidates as $row) {
            $stats['checked']++;

            try {
                // An Initiated payment is one bKash is waiting on *us* to
                // execute: the customer authorised with their PIN and then
                // vanished. Querying it will report "Initiated" forever, so it
                // has to be executed. If they never actually authorised,
                // execute is refused with 2056 and nothing happens.
                //
                // A Completed payment has already moved money, so only the
                // invoice credit is outstanding — query, never re-execute.
                $executeFirst = $row->state === PaymentState::Initiated->value;

                $result = $this->payments->settle((string) $row->payment_id, $executeFirst);
            } catch (Throwable $e) {
                $stats['errors']++;
                $this->logger->event('Reconcile error', [
                    'payment_id' => $row->payment_id,
                    'error'      => $e->getMessage(),
                ]);

                continue;
            }

            match (true) {
                $result->state === PaymentState::Settled => $stats['settled']++,
                $result->state === PaymentState::Failed  => $stats['failed']++,
                default                                  => $stats['pending']++,
            };

            if ($result->state === PaymentState::Settled) {
                $this->logger->event('Reconciled a payment the callback missed', [
                    'payment_id' => $row->payment_id,
                    'invoice_id' => $result->invoiceId,
                    'trx_id'     => $result->trxId,
                ]);
            }
        }

        $stats['abandoned'] = $this->abandonStale();
        $stats['stranded']  = $this->reportStranded();

        if ($stats['checked'] > 0 || $stats['abandoned'] > 0) {
            $this->logger->event('Reconciliation run complete', $stats);
        }

        return $stats;
    }

    /**
     * Close out payments the customer simply never completed, so the table
     * does not accumulate rows the cron re-queries forever.
     */
    private function abandonStale(): int
    {
        $stale = $this->repository->staleForAbandonment($this->settings->abandonAfterHours());

        foreach ($stale as $row) {
            $this->repository->setState((string) $row->payment_id, PaymentState::Abandoned);
        }

        return count($stale);
    }

    /**
     * Completed at bKash but still not credited after the whole window.
     *
     * Never auto-abandoned — money moved. Surfaced loudly instead, because
     * this is the one case that needs a human.
     */
    private function reportStranded(): int
    {
        $stranded = $this->repository->strandedCompleted($this->settings->reconcileWindowDays());

        foreach ($stranded as $row) {
            $this->logger->transaction([
                'payment_id' => $row->payment_id,
                'invoice_id' => $row->invoice_id,
                'trx_id'     => $row->trx_id,
                'amount'     => $row->amount,
                'note'       => 'Completed at bKash but never credited to the invoice. Needs manual review.',
            ], 'Error');
        }

        return count($stranded);
    }
}
