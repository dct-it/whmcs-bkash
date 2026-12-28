<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Exception;

/**
 * The grant/refresh call itself was rejected — bad credentials, wrong
 * environment, or a MID that is not provisioned for this API generation.
 *
 * Separate from a plain ApiException because the remedy is completely
 * different: a payment rejection is the customer's problem, a token rejection
 * is the admin's. bKash does not make this easy to spot — v1 answers a bad
 * credential with HTTP 200 and statusCode 9999 ("System error"), which is
 * indistinguishable from a transient fault unless you know it came from the
 * token endpoint.
 */
class TokenException extends ApiException
{
}
