#!/usr/bin/env php
<?php
/**
 * Wallet Hourly Billing Cron Script
 * Run every hour via system cron:
 *   0 * * * * php /path/to/whmcs/modules/addons/wallet/cron/hourly_billing.php >> /var/log/wallet_billing.log 2>&1
 *
 * Or add to WHMCS cron hooks (see hooks.php AfterCronJob hook).
 */

define('WHMCS_ROOT', realpath(__DIR__ . '/../../../../..'));

if (!file_exists(WHMCS_ROOT . '/init.php')) {
    die("[ERROR] WHMCS root not found. Set WHMCS_ROOT correctly.\n");
}

// Bootstrap WHMCS
define('ROOTDIR', WHMCS_ROOT);
define('ABSPATH', WHMCS_ROOT . DIRECTORY_SEPARATOR);
require_once WHMCS_ROOT . '/init.php';
require_once WHMCS_ROOT . '/includes/api.php';

require_once __DIR__ . '/../lib/WalletManager.php';
require_once __DIR__ . '/../lib/TransactionLogger.php';
require_once __DIR__ . '/../lib/HourlyBilling.php';

use WHMCS\Database\Capsule;

// Prevent concurrent runs using a lock file
$lockFile = sys_get_temp_dir() . '/wallet_hourly_billing.lock';

if (file_exists($lockFile)) {
    $lockAge = time() - filemtime($lockFile);
    if ($lockAge < 3600) {  // Lock valid for up to 1 hour
        echo "[" . date('Y-m-d H:i:s') . "] Another billing process is running (lock age: {$lockAge}s). Exiting.\n";
        exit(0);
    }
    // Stale lock – remove it
    unlink($lockFile);
}

file_put_contents($lockFile, getmypid());

try {
    // Check if hourly billing is enabled
    $enabled = Capsule::table('tbladdonmodules')
        ->where('module', 'wallet')
        ->where('setting', 'hourly_cron_enabled')
        ->value('value');

    if ($enabled !== 'on') {
        echo "[" . date('Y-m-d H:i:s') . "] Hourly billing is disabled in config. Exiting.\n";
        unlink($lockFile);
        exit(0);
    }

    echo "[" . date('Y-m-d H:i:s') . "] Starting wallet hourly billing cycle...\n";

    $billing = new \Wallet\HourlyBilling();
    $results = $billing->runBillingCycle();

    echo "[" . date('Y-m-d H:i:s') . "] Billing cycle complete:\n";
    echo "  Processed  : {$results['processed']}\n";
    echo "  Success    : {$results['success']}\n";
    echo "  Insufficient: {$results['insufficient']}\n";
    echo "  Errors     : {$results['errors']}\n";

    // Update last run time in config
    Capsule::table('tbladdonmodules')->updateOrInsert(
        ['module' => 'wallet', 'setting' => 'last_hourly_run'],
        ['value' => date('Y-m-d H:i:s')]
    );

} catch (\Exception $e) {
    echo "[" . date('Y-m-d H:i:s') . "] ERROR: " . $e->getMessage() . "\n";
    logActivity("Wallet Cron ERROR: " . $e->getMessage());
} finally {
    if (file_exists($lockFile)) {
        unlink($lockFile);
    }
}

exit(0);
