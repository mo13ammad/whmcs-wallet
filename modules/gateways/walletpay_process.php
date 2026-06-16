<?php
/**
 * WalletPay payment processor
 * Handles the POST from walletpay_link()
 */

define('WHMCS_ROOT', realpath(__DIR__ . '/../../..'));
require_once WHMCS_ROOT . '/init.php';
require_once WHMCS_ROOT . '/includes/api.php';
require_once __DIR__ . '/../addons/wallet/lib/WalletManager.php';
require_once __DIR__ . '/../addons/wallet/lib/TransactionLogger.php';

use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("Direct access not permitted");
}

$invoiceId  = (int) ($_POST['invoice_id'] ?? 0);
$clientId   = (int) ($_POST['client_id'] ?? 0);
$amount     = (float) ($_POST['amount'] ?? 0);
$returnUrl  = $_POST['return_url'] ?? 'clientarea.php';
$csrfToken  = $_POST['csrf_token'] ?? '';
$isPartial  = !empty($_POST['partial']);

// Validate session
if (!isset($_SESSION['uid']) || (int) $_SESSION['uid'] !== $clientId) {
    _walletpay_redirect($returnUrl . '&error=auth');
}

// CSRF validation
$sessionKey = 'walletpay_csrf_' . $invoiceId;
if (!isset($_SESSION[$sessionKey]) || !hash_equals($_SESSION[$sessionKey], $csrfToken)) {
    _walletpay_redirect($returnUrl . '&error=csrf');
}
unset($_SESSION[$sessionKey]);

// Verify invoice belongs to client and is unpaid
$invoice = Capsule::table('tblinvoices')
    ->where('id', $invoiceId)
    ->where('userid', $clientId)
    ->where('status', 'Unpaid')
    ->first();

if (!$invoice) {
    _walletpay_redirect($returnUrl . '&error=invoice');
}

$manager = new \Wallet\WalletManager();
$logger  = new \Wallet\TransactionLogger();

$result = $manager->payInvoiceFromWallet($clientId, $invoiceId);

if ($result['paid'] ?? false) {
    // Full payment succeeded
    $logger->logServicePayment($clientId, $result['wallet_used'], $invoiceId, false);
    _walletpay_redirect('viewinvoice.php?id=' . $invoiceId . '&paidsuccess=1');
}

if ($result['partial'] ?? false) {
    // Partial payment applied – redirect back to invoice for remaining gateway payment
    $logger->logServicePayment($clientId, $result['wallet_used'], $invoiceId, true);
    _walletpay_redirect('viewinvoice.php?id=' . $invoiceId . '&partialapplied=1&wallet_used=' . $result['wallet_used']);
}

// Something went wrong
logActivity("WalletPay: Payment failed for invoice #{$invoiceId} client #{$clientId}: " . ($result['error'] ?? 'Unknown'));
_walletpay_redirect($returnUrl . '&error=payment_failed');

function _walletpay_redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}
