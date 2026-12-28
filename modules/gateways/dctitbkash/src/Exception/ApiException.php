<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Exception;

use DCTIT\Bkash\Api\ApiError;

/** bKash returned a well-formed rejection. */
class ApiException extends BkashException
{
    public function __construct(private readonly ApiError $error)
    {
        parent::__construct($error->messageEn);
    }

    public function error(): ApiError
    {
        return $this->error;
    }

    public function code(): string
    {
        return $this->error->code;
    }

    public function isAuthFailure(): bool
    {
        return $this->error->isAuthFailure();
    }
}
