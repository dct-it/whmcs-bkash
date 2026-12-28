<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Webhook;

/**
 * An AWS SNS envelope, as bKash's Instant Payment Notification delivers it.
 *
 * Parsing only — verification lives in SnsVerifier so the two can be reasoned
 * about (and tested) separately.
 */
final class SnsMessage
{
    public const TYPE_SUBSCRIPTION   = 'SubscriptionConfirmation';
    public const TYPE_NOTIFICATION   = 'Notification';
    public const TYPE_UNSUBSCRIBE    = 'UnsubscribeConfirmation';

    /**
     * The exact fields, in the exact order, that SNS signs. Absent keys are
     * skipped; order is part of the contract and must not be sorted.
     */
    private const SIGNABLE_NOTIFICATION = [
        'Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type',
    ];

    private const SIGNABLE_SUBSCRIPTION = [
        'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type',
    ];

    private function __construct(public readonly array $payload)
    {
    }

    public static function fromJson(string $body): ?self
    {
        $decoded = json_decode($body, true);

        if (!is_array($decoded) || empty($decoded['Type'])) {
            return null;
        }

        return new self($decoded);
    }

    public function get(string $key, string $default = ''): string
    {
        $value = $this->payload[$key] ?? null;

        return is_scalar($value) ? (string) $value : $default;
    }

    public function type(): string
    {
        return $this->get('Type');
    }

    public function isNotification(): bool
    {
        return $this->type() === self::TYPE_NOTIFICATION;
    }

    public function isSubscriptionConfirmation(): bool
    {
        return $this->type() === self::TYPE_SUBSCRIPTION;
    }

    public function signatureVersion(): string
    {
        return $this->get('SignatureVersion', '1');
    }

    public function signature(): string
    {
        return $this->get('Signature');
    }

    public function signingCertUrl(): string
    {
        return $this->get('SigningCertURL');
    }

    public function subscribeUrl(): string
    {
        return $this->get('SubscribeURL');
    }

    /**
     * The canonical string SNS signed: "Key\nValue\n" for each signable field
     * that is present.
     */
    public function stringToSign(): string
    {
        $keys = $this->isSubscriptionConfirmation() || $this->type() === self::TYPE_UNSUBSCRIBE
            ? self::SIGNABLE_SUBSCRIPTION
            : self::SIGNABLE_NOTIFICATION;

        $string = '';

        foreach ($keys as $key) {
            if (isset($this->payload[$key]) && is_scalar($this->payload[$key])) {
                $string .= $key . "\n" . $this->payload[$key] . "\n";
            }
        }

        return $string;
    }

    /**
     * The bKash transaction payload, carried as a JSON *string* inside Message.
     *
     * @return array<string,mixed>
     */
    public function transaction(): array
    {
        $decoded = json_decode($this->get('Message'), true);

        return is_array($decoded) ? $decoded : [];
    }
}
