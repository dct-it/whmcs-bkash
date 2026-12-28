<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Support;

use DCTIT\Bkash\Api\ApiError;

/**
 * Customer-facing strings, in the client's language where possible.
 *
 * For bKash errors the preference order is deliberate:
 *   1. bKash's own Bangla text (V2 `errorMessageBn`) when the client reads Bangla
 *   2. our translated table, keyed by error code
 *   3. bKash's own English text (V2 `errorMessageEn`)
 *   4. a generic message
 *
 * bKash's wording is preferred over ours where it exists because it stays
 * current without us shipping an update; ours exists because v1 supplies no
 * Bangla at all and its English is terse.
 */
final class Lang
{
    private static ?array $strings = null;
    private static ?array $fallback = null;
    private static ?string $locale = null;

    public static function get(string $key, string $default = ''): string
    {
        self::load();

        return self::$strings[$key] ?? self::$fallback[$key] ?? $default;
    }

    /** Best available message for a bKash rejection. */
    public static function bkashError(ApiError $error): string
    {
        self::load();

        if (self::isBangla()) {
            if ($error->messageBn !== null && $error->messageBn !== '') {
                return $error->messageBn;
            }

            $translated = self::$strings['bkash'][$error->code] ?? null;

            if ($translated !== null) {
                return $translated;
            }
        }

        $table = self::$fallback['bkash'] ?? [];

        return $table[$error->code]
            ?? ($error->messageEn !== '' ? $error->messageEn : self::get('unexpected'));
    }

    /** Look up a bare code, for messages passed through a redirect. */
    public static function bkashCode(string $code): string
    {
        self::load();

        if (self::isBangla() && isset(self::$strings['bkash'][$code])) {
            return self::$strings['bkash'][$code];
        }

        return self::$fallback['bkash'][$code] ?? self::get('unexpected');
    }

    public static function isBangla(): bool
    {
        return self::locale() === 'bangla';
    }

    /**
     * WHMCS records the active client-area language in the session; the system
     * default is the fallback for pages that never set it.
     */
    public static function locale(): string
    {
        if (self::$locale !== null) {
            return self::$locale;
        }

        $language = (string) ($_SESSION['Language'] ?? $GLOBALS['CONFIG']['Language'] ?? 'english');
        $language = strtolower($language);

        $isBangla = str_contains($language, 'bengali')
            || str_contains($language, 'bangla')
            || str_contains($language, 'bn');

        return self::$locale = $isBangla ? 'bangla' : 'english';
    }

    /** Override the detected language — used by tests and the admin area. */
    public static function setLocale(?string $locale): void
    {
        self::$locale  = $locale;
        self::$strings = null;
    }

    private static function load(): void
    {
        self::$fallback ??= self::read('english');
        self::$strings ??= self::locale() === 'english'
            ? self::$fallback
            : self::read(self::locale());
    }

    private static function read(string $locale): array
    {
        $file = dirname(__DIR__, 2) . '/lang/' . $locale . '.php';

        if (!is_file($file)) {
            return [];
        }

        $strings = require $file;

        return is_array($strings) ? $strings : [];
    }
}
