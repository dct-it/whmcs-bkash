<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Storage;

use DCTIT\Bkash\Api\KeyValueStore;
use Throwable;
use WHMCS\Database\Capsule;

/**
 * Key/value scratch space in the WHMCS database.
 *
 * Backs the API token cache, detected API version, schema version and webhook
 * subscription state. One small table beats four bespoke ones.
 */
final class MetaStore implements KeyValueStore
{
    public const TABLE = 'mod_dctitbkash_meta';

    /** @var array<string,array|null> */
    private array $memo = [];

    public function get(string $key): ?array
    {
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        try {
            $row = Capsule::table(self::TABLE)->where('meta_key', $key)->first(['meta_value']);
        } catch (Throwable) {
            // Table not created yet (module never configured). Behave as empty
            // rather than fataling on a client-facing page.
            return $this->memo[$key] = null;
        }

        if ($row === null || $row->meta_value === null) {
            return $this->memo[$key] = null;
        }

        $decoded = json_decode((string) $row->meta_value, true);

        return $this->memo[$key] = is_array($decoded) ? $decoded : null;
    }

    public function put(string $key, array $value): void
    {
        $payload = [
            'meta_value' => json_encode($value, JSON_UNESCAPED_SLASHES),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        try {
            $affected = Capsule::table(self::TABLE)->where('meta_key', $key)->update($payload);

            if ($affected === 0) {
                Capsule::table(self::TABLE)->insert($payload + ['meta_key' => $key]);
            }
        } catch (Throwable) {
            // A duplicate-key race means a concurrent request stored it first,
            // which is fine — both wrote an equally valid token.
            return;
        }

        $this->memo[$key] = $value;
    }

    public function forget(string $key): void
    {
        try {
            Capsule::table(self::TABLE)->where('meta_key', $key)->delete();
        } catch (Throwable) {
            // Nothing to forget.
        }

        unset($this->memo[$key]);
    }
}
