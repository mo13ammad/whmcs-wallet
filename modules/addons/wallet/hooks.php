<?php
/**
 * Wallet Module Hooks
 * تمام هوک‌های WHMCS مورد نیاز کیف پول
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/lib/WalletManager.php';
require_once __DIR__ . '/lib/TransactionLogger.php';
require_once __DIR__ . '/lib/HourlyBilling.php';

// ---------------------------------------------------------------------------
// 1. Auto-credit wallet when a top-up invoice is paid
// ---------------------------------------------------------------------------

add_hook('InvoicePaid', 1, function (array $vars) {
    $invoiceId = (int) $vars['invoiceid'];

    $isTopup = Capsule::table('mod_wallet_topup_orders')
        ->where('invoice_id', $invoiceId)
        ->where('status', 'pending')
        ->exists();

    if (!$isTopup) {
        return;
    }

    $manager = new \Wallet\WalletManager();
    $manager->processPaidTopup($invoiceId);
});

// ---------------------------------------------------------------------------
// 2. Apply wallet balance when any invoice is created (if client has wallet)
//    Only triggers automatic deduction when partial payment is enabled
// ---------------------------------------------------------------------------

add_hook('InvoiceCreated', 1, function (array $vars) {
    $invoiceId = (int) $vars['invoiceid'];
    $clientId  = (int) $vars['userid'];

    // Don't touch top-up invoices
    $isTopup = Capsule::table('mod_wallet_topup_orders')
        ->where('invoice_id', $invoiceId)
        ->exists();
    if ($isTopup) {
        return;
    }

    $manager = new \Wallet\WalletManager();

    $allowPartial = $manager->getConfig('allow_partial_payment');
    $allowChoice  = $manager->getConfig('allow_payment_choice');

    // If choice is allowed, we don't auto-apply – user decides at checkout
    if ($allowChoice === 'on') {
        return;
    }

    // Auto-apply wallet if partial payment is enabled
    if ($allowPartial === 'on') {
        $balance = $manager->getBalance($clientId);
        if ($balance > 0) {
            $manager->payInvoiceFromWallet($clientId, $invoiceId);
        }
    }
});

// ---------------------------------------------------------------------------
// 3. Client-area checkout: inject wallet payment option into invoice view
// ---------------------------------------------------------------------------

add_hook('ClientAreaPageViewInvoice', 1, function (array $vars) {
    $invoiceId = (int) ($vars['invoiceid'] ?? 0);
    if (!$invoiceId) {
        return [];
    }

    $clientId = (int) ($_SESSION['uid'] ?? 0);
    if (!$clientId) {
        return [];
    }

    $manager = new \Wallet\WalletManager();

    $allowChoice  = $manager->getConfig('allow_payment_choice');
    $allowPartial = $manager->getConfig('allow_partial_payment');

    $balance = $manager->getBalance($clientId);
    $invoice = Capsule::table('tblinvoices')
        ->where('id', $invoiceId)
        ->where('userid', $clientId)
        ->where('status', 'Unpaid')
        ->first();

    if (!$invoice) {
        return [];
    }

    $invoiceTotal = (float) $invoice->total;
    $canFullPay   = $balance >= $invoiceTotal;
    $canPartialPay = $allowPartial === 'on' && $balance > 0 && !$canFullPay;

    // Handle POST: client chose wallet payment
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['wallet_pay'])) {
        $token = $_POST['wallet_pay_token'] ?? '';
        if (!_wallet_verify_csrf($token)) {
            return ['wallet_error' => 'Invalid security token'];
        }

        $result = $manager->payInvoiceFromWallet($clientId, $invoiceId);

        if ($result['paid'] ?? false) {
            header('Location: viewinvoice.php?id=' . $invoiceId . '&paidsuccess=1');
            exit;
        }

        if ($result['partial'] ?? false) {
            header('Location: viewinvoice.php?id=' . $invoiceId . '&partialapplied=1&wallet_used=' . $result['wallet_used']);
            exit;
        }
    }

    $lang       = _wallet_hook_lang();
    $csrfToken  = _wallet_generate_csrf();
    $walletLink = 'index.php?m=wallet';

    $html = '';

    if ($allowChoice === 'on' && ($canFullPay || $canPartialPay)) {
        $walletBalanceFmt = number_format($balance, 2);
        $invoiceTotalFmt  = number_format($invoiceTotal, 2);

        $html .= <<<HTML
<div class="panel panel-info wallet-payment-panel" style="margin-top:20px;border-color:#1a73e8;">
    <div class="panel-heading" style="background:#1a73e8;color:#fff;">
        <h4><i class="fa fa-wallet"></i> {$lang['pay_with_wallet']}</h4>
    </div>
    <div class="panel-body">
        <p>{$lang['wallet_balance']}: <strong>{$walletBalanceFmt}</strong></p>
        <p>{$lang['invoice_total']}: <strong>{$invoiceTotalFmt}</strong></p>
HTML;

        if ($canFullPay) {
            $html .= "<p class=\"text-success\">{$lang['sufficient_balance']}</p>";
        } else {
            $remaining = round($invoiceTotal - $balance, 2);
            $remainingFmt = number_format($remaining, 2);
            $html .= "<p class=\"text-warning\">{$lang['partial_payment_info']}: {$walletBalanceFmt} {$lang['from_wallet']}, {$remainingFmt} {$lang['from_gateway']}</p>";
        }

        $html .= <<<HTML
        <form method="post">
            <input type="hidden" name="wallet_pay" value="1">
            <input type="hidden" name="wallet_pay_token" value="{$csrfToken}">
            <button type="submit" class="btn btn-info btn-lg">
                <i class="fa fa-check-circle"></i> {$lang['pay_with_wallet']}
            </button>
        </form>
    </div>
</div>
HTML;
    } elseif ($balance > 0) {
        $walletBalanceFmt = number_format($balance, 2);
        $html .= "<div class=\"alert alert-info\">{$lang['wallet_balance']}: <strong>{$walletBalanceFmt}</strong> &mdash; <a href=\"{$walletLink}\">{$lang['manage_wallet']}</a></div>";
    }

    return ['wallet_payment_html' => $html];
});

// ---------------------------------------------------------------------------
// 4. Inject wallet info into client area pages
// ---------------------------------------------------------------------------

add_hook('ClientAreaHeadOutput', 1, function (array $vars) {
    $clientId = (int) ($_SESSION['uid'] ?? 0);
    if (!$clientId) {
        return '';
    }

    $manager = new \Wallet\WalletManager();
    $balance = $manager->getBalance($clientId);
    $lang    = _wallet_hook_lang();

    $balanceFmt = number_format($balance, 2);
    $walletLink = 'index.php?m=wallet';

    return <<<HTML
<style>
.wallet-badge { background:#1a73e8; color:#fff; padding:3px 10px; border-radius:12px; font-size:0.85em; }
.wallet-topbar a { color:#fff; text-decoration:none; }
</style>
HTML;
});

add_hook('ClientAreaNavBarOutput', 1, function (array $vars) {
    $clientId = (int) ($_SESSION['uid'] ?? 0);
    if (!$clientId) {
        return null;
    }

    $manager = new \Wallet\WalletManager();
    $balance = $manager->getBalance($clientId);
    $lang    = _wallet_hook_lang();

    $balanceFmt = number_format($balance, 2);

    return [
        'name'  => 'Wallet',
        'label' => $lang['wallet'] . ' <span class="badge">' . $balanceFmt . '</span>',
        'uri'   => 'index.php?m=wallet',
        'icon'  => 'fa-wallet',
        'order' => 50,
    ];
});

// ---------------------------------------------------------------------------
// 5. Hourly billing trigger via WHMCS daily cron (fires daily, we check per-hour)
//    For true hourly: set up a system cron every hour to call cron/hourly_billing.php
// ---------------------------------------------------------------------------

add_hook('AfterCronJob', 1, function () {
    $manager = new \Wallet\WalletManager();
    if ($manager->getConfig('hourly_cron_enabled') !== 'on') {
        return;
    }

    // Only run once per hour (prevent multiple fires from AfterCronJob)
    $lastRun = Capsule::table('tbladdonmodules')
        ->where('module', 'wallet')
        ->where('setting', 'last_hourly_run')
        ->value('value');

    if ($lastRun && strtotime($lastRun) > strtotime('-55 minutes')) {
        return;
    }

    // Update last run timestamp
    Capsule::table('tbladdonmodules')->updateOrInsert(
        ['module' => 'wallet', 'setting' => 'last_hourly_run'],
        ['value' => date('Y-m-d H:i:s')]
    );

    $billing = new \Wallet\HourlyBilling();
    $billing->runBillingCycle();
});

// ---------------------------------------------------------------------------
// 6. When a service is cancelled/terminated: stop hourly billing
// ---------------------------------------------------------------------------

add_hook('CancellationRequest', 1, function (array $vars) {
    $serviceId = (int) ($vars['relid'] ?? 0);
    if (!$serviceId) return;

    $billing = new \Wallet\HourlyBilling();
    $billing->unregisterService($serviceId);
});

add_hook('AfterModuleTerminate', 1, function (array $vars) {
    $serviceId = (int) ($vars['params']['serviceid'] ?? 0);
    if (!$serviceId) return;

    $billing = new \Wallet\HourlyBilling();
    $billing->unregisterService($serviceId);
});

// ---------------------------------------------------------------------------
// 7. Add wallet module link to client area sidebar
// ---------------------------------------------------------------------------

add_hook('ClientAreaSidebars', 1, function ($sidebar) {
    $clientId = (int) ($_SESSION['uid'] ?? 0);
    if (!$clientId) return;

    $manager = new \Wallet\WalletManager();
    $balance = $manager->getBalance($clientId);
    $lang    = _wallet_hook_lang();

    $primarySidebar = $sidebar->getPrimary();
    $panel = $primarySidebar->addChild('WalletPanel', [
        'name'   => $lang['wallet'],
        'label'  => $lang['wallet'],
        'order'  => 150,
        'icon'   => 'fa-wallet',
    ]);
    $panel->addChild('WalletBalance', [
        'name'  => $lang['balance'] . ': ' . number_format($balance, 2),
        'label' => $lang['balance'] . ': ' . number_format($balance, 2),
        'uri'   => 'index.php?m=wallet',
        'order' => 10,
        'icon'  => 'fa-coins',
    ]);
    $panel->addChild('WalletTopup', [
        'name'  => $lang['topup_wallet'],
        'label' => $lang['topup_wallet'],
        'uri'   => 'index.php?m=wallet&action=topup',
        'order' => 20,
        'icon'  => 'fa-plus-circle',
    ]);
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function _wallet_hook_lang(): array
{
    $langFile = __DIR__ . '/lang/english.php';
    $lang = [];

    if (isset($_SESSION['Language'])) {
        $candidate = __DIR__ . '/lang/' . strtolower($_SESSION['Language']) . '.php';
        if (file_exists($candidate)) $langFile = $candidate;
    }

    include $langFile;
    return $lang;
}

function _wallet_generate_csrf(): string
{
    if (empty($_SESSION['wallet_csrf'])) {
        $_SESSION['wallet_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['wallet_csrf'];
}

function _wallet_verify_csrf(string $token): bool
{
    return isset($_SESSION['wallet_csrf']) && hash_equals($_SESSION['wallet_csrf'], $token);
}
