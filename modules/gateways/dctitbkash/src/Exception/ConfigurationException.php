<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Exception;

/** The module is misconfigured — missing credentials, wrong currency, etc. */
class ConfigurationException extends BkashException
{
}
