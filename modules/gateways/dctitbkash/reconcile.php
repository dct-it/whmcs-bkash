<?php

/**
 * Run bKash reconciliation on demand.
 *
 * The same work the AfterCronJob hook does on every system cron run, callable
 * directly — useful for testing recovery without waiting for the next cron, and
 * as a dedicated cron entry for anyone who wants reconciliation on a tighter
 * schedule than their WHMCS cron.
 *
 *   php modules/gateways/dctitbkash/reconcile.php
 *   php modules/gateways/dctitbkash/reconcile.php --limit=100
 *
 * CLI only — it is inside the web root, so a browser must never be able to
 * trigger it.
 */

declare(strict_types=1);

use DCTIT\Bkash\Module;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/autoload.php';

$limit = 25;

foreach ($argv as $argument) {
    if (str_starts_with($argument, '--limit=')) {
        $limit = max(1, (int) substr($argument, 8));
    }
}

$module = Module::boot();

if (!$module->settings()->isActive()) {
    fwrite(STDERR, "The bKash gateway is not active.\n");
    exit(1);
}

if (!$module->settings()->reconciliationEnabled()) {
    fwrite(STDERR, "Reconciliation is disabled in the gateway settings.\n");
    exit(1);
}

printf(
    "Reconciling bKash payments older than %d minute(s), limit %d…\n",
    $module->settings()->reconcileAfterMinutes(),
    $limit
);

$stats = $module->reconciler()->run($limit);

foreach ($stats as $key => $value) {
    printf("  %-10s %d\n", $key, $value);
}

if ($stats['checked'] === 0) {
    echo "\nNothing to reconcile. A payment must be at least "
        . $module->settings()->reconcileAfterMinutes()
        . " minute(s) old and still unresolved to be picked up.\n";
}

exit(0);
