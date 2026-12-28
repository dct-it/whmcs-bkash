<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Api;

/**
 * Small key/value persistence contract.
 *
 * Started life as a token cache and now also backs the detected API version,
 * the SNS signing-certificate cache and the invoice-mutation capability flag —
 * hence the general name.
 *
 * It is an interface so the API layer can be exercised without a WHMCS
 * database; see tools/ArrayKeyValueStore.php, used by both check suites.
 * MetaStore is the real implementation.
 */
interface KeyValueStore
{
    public function get(string $key): ?array;

    public function put(string $key, array $value): void;

    public function forget(string $key): void;
}
