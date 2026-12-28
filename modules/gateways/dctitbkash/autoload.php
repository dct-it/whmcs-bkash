<?php

/**
 * Minimal PSR-4 autoloader for the DCTIT bKash gateway.
 *
 * WHMCS ships its own Composer vendor tree, so the module deliberately avoids
 * adding one of its own — dropping a second autoloader into the same request
 * is a reliable way to trigger class conflicts across WHMCS versions.
 */

declare(strict_types=1);

if (defined('DCTITBKASH_AUTOLOADER_REGISTERED')) {
    return;
}

define('DCTITBKASH_AUTOLOADER_REGISTERED', true);
define('DCTITBKASH_DIR', __DIR__);

spl_autoload_register(static function (string $class): void {
    $prefix = 'DCTIT\\Bkash\\';
    $length = strlen($prefix);

    if (strncmp($prefix, $class, $length) !== 0) {
        return;
    }

    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, $length));
    $file     = __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $relative . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});
