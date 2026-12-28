<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Storage;

use Illuminate\Database\Schema\Blueprint;
use Throwable;
use WHMCS\Database\Capsule;

/**
 * Versioned schema installer.
 *
 * Runs from the gateway's _config() — i.e. when an admin opens the settings
 * page — never on every request. The old module ran a hasTable() query on every
 * single page load that included the gateway file.
 *
 * Because copies of this module live on servers we do not control, migrations
 * are append-only and each step is guarded: never rewrite a past step, add a
 * new one.
 */
final class Migrator
{
    public const SCHEMA_VERSION = 1;

    private const VERSION_KEY = 'schema_version';

    public function __construct(private readonly MetaStore $meta)
    {
    }

    public function needsMigration(): bool
    {
        return $this->currentVersion() < self::SCHEMA_VERSION;
    }

    public function currentVersion(): int
    {
        try {
            if (!Capsule::schema()->hasTable(MetaStore::TABLE)) {
                return 0;
            }

            return (int) ($this->meta->get(self::VERSION_KEY)['value'] ?? 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Bring the schema up to date.
     *
     * @return string[] Human-readable notes for anything that went wrong.
     */
    public function migrate(): array
    {
        $errors = [];

        try {
            $this->createMetaTable();

            if ($this->currentVersion() < 1) {
                $this->createPaymentsTable();
                $this->createAgreementsTable();
                $this->meta->put(self::VERSION_KEY, ['value' => 1]);
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }

        return $errors;
    }

    private function createMetaTable(): void
    {
        if (Capsule::schema()->hasTable(MetaStore::TABLE)) {
            return;
        }

        Capsule::schema()->create(MetaStore::TABLE, static function (Blueprint $table): void {
            // 191 keeps the index within the 767-byte limit on utf8mb4 under
            // older MySQL, which plenty of WHMCS hosts still run.
            $table->string('meta_key', 191)->primary();
            $table->longText('meta_value')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    private function createPaymentsTable(): void
    {
        if (Capsule::schema()->hasTable(PaymentRepository::TABLE)) {
            return;
        }

        Capsule::schema()->create(PaymentRepository::TABLE, static function (Blueprint $table): void {
            $table->increments('id');

            $table->string('payment_id', 100)->unique();
            // Nullable until the payment completes, but unique once set — this
            // is the database-level guarantee that one bKash transaction can
            // never be credited to two invoices.
            $table->string('trx_id', 100)->nullable()->unique();

            $table->unsignedInteger('invoice_id')->index();
            $table->unsignedInteger('client_id')->default(0)->index();

            $table->string('agreement_id', 191)->nullable();
            $table->string('payer_reference', 64)->nullable();
            $table->string('merchant_invoice_number', 100)->nullable();

            // bKash's per-payment callback token, stored at create time and
            // compared when the customer is redirected back.
            $table->string('signature', 64)->nullable();
            // Our own HMAC nonce, so authenticity does not rest on bKash's
            // 10-character signature alone.
            $table->string('nonce', 64)->nullable();

            $table->decimal('amount', 16, 2)->default(0);
            $table->decimal('refunded_amount', 16, 2)->default(0);
            $table->string('currency', 8)->default('BDT');

            $table->string('intent', 20)->default('sale');
            $table->string('api_version', 20)->nullable();
            $table->string('state', 20)->default('initiated')->index();
            $table->string('customer_msisdn', 32)->nullable();

            $table->longText('raw_create')->nullable();
            $table->longText('raw_execute')->nullable();

            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->dateTime('settled_at')->nullable();
        });
    }

    private function createAgreementsTable(): void
    {
        if (Capsule::schema()->hasTable(AgreementRepository::TABLE)) {
            return;
        }

        Capsule::schema()->create(AgreementRepository::TABLE, static function (Blueprint $table): void {
            $table->increments('id');

            $table->string('agreement_id', 191)->unique();
            $table->unsignedInteger('client_id')->index();
            $table->string('payer_reference', 64)->nullable();
            $table->string('customer_msisdn', 32)->nullable();

            $table->string('payment_id', 100)->nullable();
            $table->string('signature', 64)->nullable();
            $table->string('nonce', 64)->nullable();

            $table->string('status', 20)->default('initiated')->index();
            $table->string('api_version', 20)->nullable();

            $table->longText('raw')->nullable();

            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }
}
