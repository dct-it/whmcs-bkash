<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Exception;

/**
 * The request never produced a usable HTTP response — DNS failure, TLS error,
 * connect timeout, read timeout.
 *
 * Distinct from ApiException on purpose: a transport failure on `execute` means
 * the payment state at bKash is *unknown* and must be resolved by querying,
 * never by assuming failure.
 */
class TransportException extends BkashException
{
}
