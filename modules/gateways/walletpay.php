<?php
/**
 * WalletPay - WHMCS Payment Gateway Module
 * پرداخت از طریق کیف پول
 *
 * This gateway handles full invoice payment via wallet balance.
 * Partial payment (wallet + gateway) is handled by the addon hooks.
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/../addons/wallet/lib/WalletManager.php';
require_once __DIR__ . '/../addons/wallet/lib/TransactionLogger.php';

// ---------------------------------------------------------------------------
// Gateway metadata
// ---------------------------------------------------------------------------

function walletpay_MetaData(): array
{
    return [
        'DisplayName'                => 'Wallet / کیف پول',
        'APIVersion'                 => '1.1',
        'DisableLocalCreditCardForm' => true,
        'langPayNow'                 => 'Pay with Wallet / پرداخت با کیف پول',
    ];
}

function walletpay_config(): array
{
    return [
        'FriendlyName' => [
            'Type'  => 'System',
            'Value' => 'Wallet Payment / پرداخت از کیف پول',
        ],
        'min_topup' => [
            'FriendlyName' => 'Minimum Top-up Amount / حداقل مبلغ شارژ',
            'Type'         => 'text',
            'Size'         => '10',
            'Default'      => '1',
            'Description'  => 'Minimum amount that can be added to wallet',
        ],
    ];
}

// ---------------------------------------------------------------------------
// Payment link / redirect
// ---------------------------------------------------------------------------

function walletpay_link(array $params): string
{
    $invoiceId = (int) $params['invoiceid'];
    $clientId  = (int) $params['clientdetails']['userid'];
    $amount    = (float) $params['amount'];
    $currency  = $params['currency'];
    $langPay   = $params['langpaynow'];

    $manager    = new \Wallet\WalletManager();
    $balance    = $manager->getBalance($clientId);
    $balanceFmt = number_format($balance, 2);
    $amountFmt  = number_format($amount, 2);

    $lang = _walletpay_lang();

    $returnUrl  = $params['returnurl'];
    $actionUrl  = 'modules/gateways/walletpay_process.php';
    $csrfToken  = bin2hex(random_bytes(16));
    $_SESSION['walletpay_csrf_' . $invoiceId] = $csrfToken;

    $canPay     = $balance >= $amount;
    $canPartial = $balance > 0 && !$canPay;

    $allowPartial = Capsule::table('tbladdonmodules')
        ->where('module', 'wallet')
        ->where('setting', 'allow_partial_payment')
        ->value('value');

    $html = <<<HTML
<div class="walletpay-box" style="border:1px solid #ddd;border-radius:6px;padding:20px;background:#f9f9f9;margin-top:10px;">
    <div style="margin-bottom:10px;">
        <strong>{$lang['wallet_balance']}:</strong>
        <span style="font-size:1.3em;color:{'$canPay' ? '#28a745' : '#dc3545'};">{$balanceFmt} {$currency}</span>
    </div>
    <div style="margin-bottom:15px;">
        <strong>{$lang['invoice_total']}:</strong> {$amountFmt} {$currency}
    </div>
HTML;

    if ($canPay) {
        $html .= <<<HTML
    <p class="text-success" style="color:#28a745"><i>&#10003;</i> {$lang['sufficient_balance']}</p>
    <form method="post" action="{$actionUrl}">
        <input type="hidden" name="invoice_id" value="{$invoiceId}">
        <input type="hidden" name="client_id" value="{$clientId}">
        <input type="hidden" name="amount" value="{$amount}">
        <input type="hidden" name="csrf_token" value="{$csrfToken}">
        <input type="hidden" name="return_url" value="{$returnUrl}">
        <button type="submit" class="btn btn-success btn-lg" style="width:100%">
            &#9654; {$lang['pay_with_wallet']} ({$balanceFmt} {$currency})
        </button>
    </form>
HTML;
    } elseif ($canPartial && $allowPartial === 'on') {
        $remaining    = round($amount - $balance, 2);
        $remainingFmt = number_format($remaining, 2);
        $html .= <<<HTML
    <div class="alert" style="background:#fff3cd;border:1px solid #ffc107;padding:10px;border-radius:4px;margin-bottom:10px;">
        {$lang['partial_payment_info']}: <strong>{$balanceFmt}</strong> {$lang['from_wallet']},
        <strong>{$remainingFmt}</strong> {$lang['from_gateway']}
    </div>
    <form method="post" action="{$actionUrl}">
        <input type="hidden" name="invoice_id" value="{$invoiceId}">
        <input type="hidden" name="client_id" value="{$clientId}">
        <input type="hidden" name="amount" value="{$amount}">
        <input type="hidden" name="csrf_token" value="{$csrfToken}">
        <input type="hidden" name="return_url" value="{$returnUrl}">
        <input type="hidden" name="partial" value="1">
        <button type="submit" class="btn btn-warning btn-lg" style="width:100%">
            &#9654; {$lang['partial_pay_button']} ({$balanceFmt} {$lang['from_wallet']})
        </button>
    </form>
HTML;
    } else {
        $topupLink = 'index.php?m=wallet&action=topup';
        $html .= <<<HTML
    <div class="alert" style="background:#f8d7da;border:1px solid #f5c6cb;padding:10px;border-radius:4px;">
        {$lang['insufficient_balance']}
    </div>
    <a href="{$topupLink}" class="btn btn-primary btn-lg" style="width:100%">
        + {$lang['topup_wallet']}
    </a>
HTML;
    }

    $html .= '</div>';
    return $html;
}

// ---------------------------------------------------------------------------
// Refund (admin-initiated)
// ---------------------------------------------------------------------------

function walletpay_refund(array $params): array
{
    $transactionId = $params['transid'];
    $refundAmount  = (float) $params['amount'];
    $invoiceId     = (int) $params['invoiceid'];
    $clientId      = (int) $params['clientdetails']['userid'];

    $manager = new \Wallet\WalletManager();
    $logger  = new \Wallet\TransactionLogger();

    $result = $manager->adjustBalance(
        $clientId,
        $refundAmount,
        'credit',
        'refund',
        $invoiceId,
        "Refund for invoice #{$invoiceId} (txn: {$transactionId}) / بازگشت وجه",
        'admin',
        '',
        'invoice'
    );

    if ($result['success']) {
        $logger->logRefund($clientId, $refundAmount, $invoiceId, "txn: {$transactionId}");
        return ['status' => 'success', 'rawdata' => 'Refund credited to wallet'];
    }

    return ['status' => 'error', 'rawdata' => $result['error'] ?? 'Refund failed'];
}

// ---------------------------------------------------------------------------
// Language helper
// ---------------------------------------------------------------------------

function _walletpay_lang(): array
{
    $langFile = __DIR__ . '/../addons/wallet/lang/english.php';
    $lang = [];

    if (isset($_SESSION['Language'])) {
        $candidate = __DIR__ . '/../addons/wallet/lang/' . strtolower($_SESSION['Language']) . '.php';
        if (file_exists($candidate)) $langFile = $candidate;
    }

    include $langFile;

    // Gateway-specific additions not in addon lang
    $lang['partial_pay_button']     = $lang['partial_pay_button'] ?? 'Pay Partial from Wallet';
    $lang['insufficient_balance']   = $lang['insufficient_balance'] ?? 'Insufficient wallet balance. Please top-up your wallet first.';

    return $lang;
}
