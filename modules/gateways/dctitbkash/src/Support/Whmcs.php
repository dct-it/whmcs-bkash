<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Support;

use Throwable;
use WHMCS\Database\Capsule;

/**
 * Facts about the host WHMCS installation.
 *
 * Exists mainly for one question: may a module still add a line item to a
 * published invoice?
 */
final class Whmcs
{
    private static ?string $version = null;

    /** Full version string, e.g. "9.0.2". Empty if it cannot be determined. */
    public static function version(): string
    {
        if (self::$version !== null) {
            return self::$version;
        }

        try {
            $application = \WHMCS\Application::getInstance();

            if (method_exists($application, 'getVersion')) {
                $version = (string) $application->getVersion()->getCasualString();

                if ($version !== '') {
                    return self::$version = $version;
                }
            }
        } catch (Throwable) {
            // Fall through to the database.
        }

        try {
            $value = Capsule::table('tblconfiguration')
                ->where('setting', 'Version')
                ->value('value');

            return self::$version = (string) ($value ?? '');
        } catch (Throwable) {
            return self::$version = '';
        }
    }

    public static function majorVersion(): int
    {
        $version = self::version();

        if ($version === '') {
            return 0;
        }

        return (int) explode('.', ltrim($version, 'vV'))[0];
    }

    /**
     * Note there is deliberately no allowsInvoiceItemMutation() here.
     *
     * Whether the module can change an invoice total is decided by writing and
     * then verifying the write (see Invoice\FeeService), not by comparing
     * version numbers. Measuring keeps working when WHMCS changes the rules
     * again; a version check would silently become wrong. This class exists
     * only to label log entries and the settings page.
     */

    /**
     * The client area's payment methods page.
     *
     * routePath() follows the install's friendly URL setting. The fallback is
     * the plain form of the same route, for when the helper is unavailable or
     * does not know the name.
     */
    public static function paymentMethodsUrl(string $systemUrl): string
    {
        if (function_exists('routePath')) {
            try {
                $url = (string) routePath('account-paymentmethods');

                if (str_contains($url, 'paymentmethods')) {
                    return $url;
                }
            } catch (Throwable) {
                // Fall through to the plain form.
            }
        }

        return $systemUrl . 'index.php?rp=/account/paymentmethods';
    }

    /** Reset the memo — tests only. */
    public static function setVersion(?string $version): void
    {
        self::$version = $version;
    }
}
