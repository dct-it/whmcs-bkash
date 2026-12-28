<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Exception;

/**
 * A wallet cannot be saved because one is saved already.
 *
 * Carries the message key rather than a sentence: the customer is told what to
 * do next, and that differs depending on whether we hold the saved wallet
 * (remove it first) or only bKash does (contact support).
 */
final class AgreementExistsException extends BkashException
{
    public function __construct(public readonly string $messageKey)
    {
        parent::__construct('A bKash agreement already exists: ' . $messageKey);
    }
}
