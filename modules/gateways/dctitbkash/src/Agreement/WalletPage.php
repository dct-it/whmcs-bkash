<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Agreement;

use DCTIT\Bkash\Config\Settings;
use DCTIT\Bkash\Storage\AgreementRepository;
use DCTIT\Bkash\Support\Lang;
use DCTIT\Bkash\Support\PayerReference;
use DCTIT\Bkash\Support\Whmcs;

/**
 * The saved wallet on WHMCS's own payment methods page.
 *
 * Supplies data only; the theme decides how it looks. Takes the repository
 * rather than AgreementService because this runs on a page view, and the
 * service would construct an API client.
 */
final class WalletPage
{
    /** The only messages this page will render from its query string. */
    private const MESSAGES = [
        'agreement_saved',
        'agreement_removed',
        'agreement_failed',
        'agreement_exists',
        'agreement_exists_bkash',
        'agreement_remove_failed',
    ];

    private const SUCCESS = ['agreement_saved', 'agreement_removed'];

    public function __construct(
        private readonly Settings $settings,
        private readonly AgreementRepository $agreements,
    ) {
    }

    /**
     * Where a customer goes after saving or removing a wallet without an
     * invoice. Always this one page — never an address from the request.
     */
    public function url(string $messageKey = ''): string
    {
        $url = Whmcs::paymentMethodsUrl($this->settings->systemUrl());

        if ($messageKey === '') {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?')
            . http_build_query(['bkashMsg' => $messageKey]);
    }

    /**
     * Template variables, or null when saving wallets is not on offer.
     *
     * `wallets` is a list although a customer can only save one: accounts from
     * before that rule may hold more, and each must stay removable.
     *
     * @return array<string,mixed>|null
     */
    public function variables(int $clientId, string $messageKey = ''): ?array
    {
        if ($clientId <= 0 || !$this->settings->isActive() || !$this->settings->agreementsEnabled()) {
            return null;
        }

        $wallets = array_map(
            static fn (object $row): array => [
                'agreementId' => (string) $row->agreement_id,
                'number'      => PayerReference::mask($row->customer_msisdn, $row->payer_reference),
                'savedAt'     => (string) $row->created_at,
            ],
            $this->agreements->activeForClient($clientId)
        );

        $known = in_array($messageKey, self::MESSAGES, true);

        return [
            'action'    => $this->settings->callbackUrl(),
            'wallets'   => $wallets,
            'canSave'   => $wallets === [],
            'message'   => $known ? Lang::get($messageKey) : '',
            'isSuccess' => in_array($messageKey, self::SUCCESS, true),
        ];
    }
}
