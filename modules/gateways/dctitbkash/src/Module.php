<?php

declare(strict_types=1);

namespace DCTIT\Bkash;

use DCTIT\Bkash\Api\ApiFactory;
use DCTIT\Bkash\Api\BkashApi;
use DCTIT\Bkash\Agreement\AgreementService;
use DCTIT\Bkash\Agreement\WalletPage;
use DCTIT\Bkash\Api\VersionDetector;
use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Http\HttpClient;
use DCTIT\Bkash\Invoice\FeeService;
use DCTIT\Bkash\Invoice\InvoiceService;
use DCTIT\Bkash\Payment\PaymentService;
use DCTIT\Bkash\Payment\Reconciler;
use DCTIT\Bkash\Payment\RefundService;
use DCTIT\Bkash\Storage\AgreementRepository;
use DCTIT\Bkash\Storage\MetaStore;
use DCTIT\Bkash\Storage\Migrator;
use DCTIT\Bkash\Storage\PaymentRepository;
use DCTIT\Bkash\Support\Logger;
use DCTIT\Bkash\Webhook\WebhookHandler;

/**
 * Composition root.
 *
 * WHMCS gives modules no container and calls them through free functions, so
 * wiring has to live somewhere. Everything is lazy — a client-area page that
 * merely renders a pay button should never construct an HTTP client, and a
 * misconfigured gateway should not fatal on an unrelated page.
 */
final class Module
{
    private static ?self $instance = null;

    private ?Settings $settings = null;
    private ?Logger $logger = null;
    private ?HttpClient $http = null;
    private ?MetaStore $meta = null;
    private ?BkashApi $api = null;
    private ?FeeService $fees = null;
    private ?InvoiceService $invoices = null;
    private ?PaymentService $paymentService = null;
    private ?RefundService $refundService = null;
    private ?AgreementService $agreementService = null;
    private ?Reconciler $reconciler = null;
    private ?WebhookHandler $webhookHandler = null;
    private ?PaymentRepository $payments = null;
    private ?AgreementRepository $agreements = null;

    private function __construct(private readonly ?Settings $injected = null)
    {
    }

    public static function boot(?Settings $settings = null): self
    {
        if ($settings !== null) {
            return self::$instance = new self($settings);
        }

        return self::$instance ??= new self();
    }

    /** Drop cached services — used after a settings change. */
    public static function reset(): void
    {
        self::$instance = null;
    }

    public function settings(): Settings
    {
        return $this->settings ??= $this->injected ?? Settings::load();
    }

    public function logger(): Logger
    {
        return $this->logger ??= new Logger(
            Settings::GATEWAY,
            $this->settings()->debugLogging()
        );
    }

    public function http(): HttpClient
    {
        return $this->http ??= new HttpClient($this->logger());
    }

    public function meta(): MetaStore
    {
        return $this->meta ??= new MetaStore();
    }

    public function payments(): PaymentRepository
    {
        return $this->payments ??= new PaymentRepository();
    }

    public function agreements(): AgreementRepository
    {
        return $this->agreements ??= new AgreementRepository();
    }

    public function fees(): FeeService
    {
        return $this->fees ??= new FeeService($this->settings(), $this->logger(), $this->meta());
    }

    public function invoices(): InvoiceService
    {
        return $this->invoices ??= new InvoiceService($this->settings(), $this->logger());
    }

    /** Constructs the API client — do not call on pages that only render. */
    public function paymentService(): PaymentService
    {
        return $this->paymentService ??= new PaymentService(
            $this->settings(),
            $this->api(),
            $this->payments(),
            $this->invoices(),
            $this->fees(),
            $this->logger(),
        );
    }

    public function refundService(): RefundService
    {
        return $this->refundService ??= new RefundService(
            $this->api(),
            $this->payments(),
            $this->logger(),
        );
    }

    public function agreementService(): AgreementService
    {
        return $this->agreementService ??= new AgreementService(
            $this->settings(),
            $this->api(),
            $this->agreements(),
            $this->logger(),
        );
    }

    /** Safe on page views — constructs no API client. */
    public function walletPage(): WalletPage
    {
        return new WalletPage($this->settings(), $this->agreements());
    }

    public function reconciler(): Reconciler
    {
        return $this->reconciler ??= new Reconciler(
            $this->settings(),
            $this->paymentService(),
            $this->payments(),
            $this->logger(),
        );
    }

    public function webhookHandler(): WebhookHandler
    {
        return $this->webhookHandler ??= WebhookHandler::make(
            $this->http(),
            $this->meta(),
            $this->paymentService(),
            $this->payments(),
            $this->logger(),
        );
    }

    public function migrator(): Migrator
    {
        return new Migrator($this->meta());
    }

    /**
     * The bKash client, with the API generation auto-detected unless pinned.
     */
    public function api(): BkashApi
    {
        return $this->api ??= (new ApiFactory($this->http(), $this->meta(), $this->logger()))->make(
            $this->settings()->credentials(),
            $this->settings()->environment(),
            $this->settings()->apiVersion(),
        );
    }

    public function versionDetector(): VersionDetector
    {
        return new VersionDetector(
            $this->http(),
            $this->settings()->credentials(),
            $this->settings()->environment(),
            $this->meta(),
            $this->logger(),
        );
    }
}
