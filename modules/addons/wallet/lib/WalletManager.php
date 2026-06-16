<?php
namespace Wallet;

use WHMCS\Database\Capsule;

class WalletManager
{
    // ---------------------------------------------------------------------------
    // Wallet retrieval / creation
    // ---------------------------------------------------------------------------

    public function getOrCreateWallet(int $clientId): object
    {
        $wallet = Capsule::table('mod_wallet')->where('client_id', $clientId)->first();

        if (!$wallet) {
            $currencyId = Capsule::table('tblclients')->where('id', $clientId)->value('currency') ?? 1;
            Capsule::table('mod_wallet')->insert([
                'client_id'   => $clientId,
                'balance'     => 0.00,
                'currency_id' => $currencyId,
                'created_at'  => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
            $wallet = Capsule::table('mod_wallet')->where('client_id', $clientId)->first();
        }

        return $wallet;
    }

    public function getBalance(int $clientId): float
    {
        return (float) Capsule::table('mod_wallet')
            ->where('client_id', $clientId)
            ->value('balance') ?? 0.00;
    }

    // ---------------------------------------------------------------------------
    // Balance adjustment (core method – all mutations go through here)
    // ---------------------------------------------------------------------------

    public function adjustBalance(
        int    $clientId,
        float  $amount,
        string $type,         // 'credit' | 'debit'
        string $source,       // topup | service_payment | hourly_billing | refund | admin_adjustment | partial_payment
        ?int   $referenceId   = null,
        string $description   = '',
        string $adminUser     = '',
        string $ipAddress     = '',
        string $referenceType = ''
    ): array {
        if ($amount <= 0) {
            return ['success' => false, 'error' => 'Amount must be positive'];
        }

        $wallet = $this->getOrCreateWallet($clientId);
        $balanceBefore = (float) $wallet->balance;

        if ($type === 'debit' && $balanceBefore < $amount) {
            return [
                'success'    => false,
                'error'      => 'Insufficient wallet balance',
                'balance'    => $balanceBefore,
                'required'   => $amount,
            ];
        }

        $balanceAfter = $type === 'credit'
            ? round($balanceBefore + $amount, 2)
            : round($balanceBefore - $amount, 2);

        // Atomic update with optimistic locking
        $updated = Capsule::table('mod_wallet')
            ->where('client_id', $clientId)
            ->where('balance', $balanceBefore)  // optimistic lock
            ->update([
                'balance'    => $balanceAfter,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        if (!$updated) {
            // Retry once (race condition)
            return $this->adjustBalance($clientId, $amount, $type, $source, $referenceId, $description, $adminUser, $ipAddress, $referenceType);
        }

        // Log the transaction
        $txId = Capsule::table('mod_wallet_transactions')->insertGetId([
            'wallet_id'      => $wallet->id,
            'client_id'      => $clientId,
            'amount'         => $amount,
            'type'           => $type,
            'source'         => $source,
            'reference_id'   => $referenceId,
            'reference_type' => $referenceType,
            'description'    => $description,
            'balance_before' => $balanceBefore,
            'balance_after'  => $balanceAfter,
            'ip_address'     => $ipAddress ?: ($_SERVER['REMOTE_ADDR'] ?? ''),
            'admin_user'     => $adminUser,
            'created_at'     => date('Y-m-d H:i:s'),
        ]);

        // Check low balance warning
        $this->checkLowBalanceWarning($clientId, $balanceAfter);

        return [
            'success'        => true,
            'transaction_id' => $txId,
            'balance_before' => $balanceBefore,
            'balance_after'  => $balanceAfter,
        ];
    }

    // ---------------------------------------------------------------------------
    // Invoice payment from wallet
    // ---------------------------------------------------------------------------

    /**
     * Attempt to pay an invoice using wallet balance.
     * Returns: ['paid' => bool, 'wallet_used' => float, 'remaining' => float]
     */
    public function payInvoiceFromWallet(int $clientId, int $invoiceId): array
    {
        $invoice = Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->where('userid', $clientId)
            ->where('status', 'Unpaid')
            ->first();

        if (!$invoice) {
            return ['paid' => false, 'error' => 'Invoice not found or already paid'];
        }

        $invoiceTotal = (float) $invoice->total;
        $balance      = $this->getBalance($clientId);

        if ($balance <= 0) {
            return ['paid' => false, 'wallet_used' => 0, 'remaining' => $invoiceTotal, 'error' => 'No wallet balance'];
        }

        $walletUsed = min($balance, $invoiceTotal);
        $remaining  = round($invoiceTotal - $walletUsed, 2);

        // Deduct from wallet
        $deductResult = $this->adjustBalance(
            $clientId,
            $walletUsed,
            'debit',
            'service_payment',
            $invoiceId,
            "Invoice #{$invoiceId} payment - {$walletUsed} of {$invoiceTotal}",
            '',
            '',
            'invoice'
        );

        if (!$deductResult['success']) {
            return ['paid' => false, 'error' => $deductResult['error']];
        }

        if ($remaining <= 0) {
            // Full payment from wallet – mark invoice as paid
            $this->markInvoicePaid($invoiceId, $walletUsed);
            return ['paid' => true, 'wallet_used' => $walletUsed, 'remaining' => 0, 'full' => true];
        }

        // Partial payment – update invoice total to remaining amount
        Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->update(['credit' => Capsule::raw('credit + ' . $walletUsed)]);

        return [
            'paid'        => false,
            'partial'     => true,
            'wallet_used' => $walletUsed,
            'remaining'   => $remaining,
        ];
    }

    private function markInvoicePaid(int $invoiceId, float $amount): void
    {
        Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->update(['status' => 'Paid', 'datepaid' => date('Y-m-d H:i:s')]);

        // WHMCS built-in payment processing
        if (function_exists('addInvoicePayment')) {
            addInvoicePayment($invoiceId, 'wallet-' . uniqid(), $amount, 0, 'walletpay');
        }
    }

    // ---------------------------------------------------------------------------
    // Top-up invoice creation
    // ---------------------------------------------------------------------------

    public function createTopupInvoice(int $clientId, float $amount): ?int
    {
        $currencyId = (int) (Capsule::table('tblclients')->where('id', $clientId)->value('currency') ?? 1);
        $currency   = Capsule::table('tblcurrencies')->where('id', $currencyId)->first();
        $prefix     = $currency ? $currency->prefix : '';

        // Create WHMCS invoice
        $result = localAPI('CreateInvoice', [
            'userid'     => $clientId,
            'status'     => 'Unpaid',
            'sendinvoice'=> '1',
            'itemdescription1' => "Wallet Top-up / شارژ کیف پول - {$prefix}{$amount}",
            'itemamount1'      => $amount,
            'itemtaxed1'       => '0',
        ]);

        if ($result['result'] !== 'success') {
            logActivity("Wallet: Failed to create top-up invoice for client {$clientId}: " . ($result['message'] ?? 'unknown'));
            return null;
        }

        $invoiceId = (int) $result['invoiceid'];

        Capsule::table('mod_wallet_topup_orders')->insert([
            'client_id'  => $clientId,
            'invoice_id' => $invoiceId,
            'amount'     => $amount,
            'status'     => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        logActivity("Wallet: Top-up invoice #{$invoiceId} created for client #{$clientId} - amount: {$amount}");

        return $invoiceId;
    }

    public function processPaidTopup(int $invoiceId): bool
    {
        $order = Capsule::table('mod_wallet_topup_orders')
            ->where('invoice_id', $invoiceId)
            ->where('status', 'pending')
            ->first();

        if (!$order) {
            return false;
        }

        $result = $this->adjustBalance(
            $order->client_id,
            $order->amount,
            'credit',
            'topup',
            $invoiceId,
            "Wallet top-up - Invoice #{$invoiceId} / شارژ کیف پول",
            '',
            '',
            'invoice'
        );

        if ($result['success']) {
            Capsule::table('mod_wallet_topup_orders')
                ->where('invoice_id', $invoiceId)
                ->update(['status' => 'paid', 'updated_at' => date('Y-m-d H:i:s')]);

            logActivity("Wallet: Top-up of {$order->amount} credited to client #{$order->client_id} - Invoice #{$invoiceId}");
            return true;
        }

        logActivity("Wallet: Failed to credit top-up for client #{$order->client_id} - Invoice #{$invoiceId}: " . ($result['error'] ?? ''));
        return false;
    }

    // ---------------------------------------------------------------------------
    // Hourly service minimum balance check
    // ---------------------------------------------------------------------------

    public function hasMinimumBalanceForHourlyService(int $clientId, int $serviceId): array
    {
        $hs = Capsule::table('mod_wallet_hourly_services')->where('service_id', $serviceId)->first();
        if (!$hs) {
            return ['allowed' => false, 'reason' => 'Service not configured as hourly'];
        }

        $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
        if (!$service) {
            return ['allowed' => false, 'reason' => 'Service not found'];
        }

        // Use service-level percent if set, else global config
        $percent = (float) ($hs->min_balance_percent > 0
            ? $hs->min_balance_percent
            : ($this->getConfig('min_balance_percent') ?? 20));

        $monthlyAmount  = (float) $service->amount;
        $requiredAmount = round($monthlyAmount * $percent / 100, 2);
        $balance        = $this->getBalance($clientId);

        return [
            'allowed'         => $balance >= $requiredAmount,
            'balance'         => $balance,
            'required'        => $requiredAmount,
            'monthly_amount'  => $monthlyAmount,
            'percent'         => $percent,
        ];
    }

    // ---------------------------------------------------------------------------
    // Low balance warning
    // ---------------------------------------------------------------------------

    private function checkLowBalanceWarning(int $clientId, float $newBalance): void
    {
        $threshold = (float) ($this->getConfig('low_balance_threshold') ?? 5);
        if ($threshold <= 0 || $newBalance >= $threshold) {
            return;
        }

        // Avoid spamming – check last warning sent
        $lastWarning = Capsule::table('mod_wallet_transactions')
            ->where('client_id', $clientId)
            ->where('source', 'low_balance_warning')
            ->where('created_at', '>=', date('Y-m-d H:i:s', strtotime('-24 hours')))
            ->exists();

        if ($lastWarning) {
            return;
        }

        $client = Capsule::table('tblclients')->where('id', $clientId)->first();
        if ($client) {
            sendMessage('Wallet Low Balance', $clientId, [
                'wallet_balance' => number_format($newBalance, 2),
                'threshold'      => number_format($threshold, 2),
            ]);
        }

        logActivity("Wallet: Low balance warning sent to client #{$clientId} - balance: {$newBalance}");
    }

    // ---------------------------------------------------------------------------
    // Config helper
    // ---------------------------------------------------------------------------

    public function getConfig(string $key): ?string
    {
        return Capsule::table('tbladdonmodules')
            ->where('module', 'wallet')
            ->where('setting', $key)
            ->value('value');
    }
}
