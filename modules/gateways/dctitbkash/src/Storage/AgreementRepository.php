<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Storage;

use WHMCS\Database\Capsule;

/**
 * Saved bKash wallets (agreements) per client.
 *
 * An agreement lets a returning customer pay with only their PIN. It does not
 * authorise unattended charges — see README.
 */
final class AgreementRepository
{
    public const TABLE = 'mod_dctitbkash_agreements';

    public function create(array $attributes): int
    {
        $now = date('Y-m-d H:i:s');

        return (int) Capsule::table(self::TABLE)->insertGetId($attributes + [
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function findByAgreementId(string $agreementId): ?object
    {
        if ($agreementId === '') {
            return null;
        }

        return Capsule::table(self::TABLE)->where('agreement_id', $agreementId)->first();
    }

    public function findByPaymentId(string $paymentId): ?object
    {
        if ($paymentId === '') {
            return null;
        }

        return Capsule::table(self::TABLE)->where('payment_id', $paymentId)->first();
    }

    /** Usable agreements for a client, newest first. */
    public function activeForClient(int $clientId): array
    {
        return Capsule::table(self::TABLE)
            ->where('client_id', $clientId)
            ->where('status', 'active')
            ->orderBy('id', 'desc')
            ->get()
            ->all();
    }

    public function update(string $agreementId, array $attributes): void
    {
        Capsule::table(self::TABLE)
            ->where('agreement_id', $agreementId)
            ->update($attributes + ['updated_at' => date('Y-m-d H:i:s')]);
    }

    public function updateByPaymentId(string $paymentId, array $attributes): void
    {
        Capsule::table(self::TABLE)
            ->where('payment_id', $paymentId)
            ->update($attributes + ['updated_at' => date('Y-m-d H:i:s')]);
    }

    public function delete(string $agreementId): void
    {
        Capsule::table(self::TABLE)->where('agreement_id', $agreementId)->delete();
    }
}
