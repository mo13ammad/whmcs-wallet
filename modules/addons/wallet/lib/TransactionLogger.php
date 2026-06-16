<?php
namespace Wallet;

use WHMCS\Database\Capsule;

/**
 * Structured activity logger for the wallet module.
 * Writes to WHMCS activity log and to a dedicated module log file.
 */
class TransactionLogger
{
    private string $logFile;

    public function __construct()
    {
        $this->logFile = __DIR__ . '/../logs/wallet.log';
        $logDir = dirname($this->logFile);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0750, true);
        }
    }

    // ---------------------------------------------------------------------------
    // Public log methods
    // ---------------------------------------------------------------------------

    public function logTopup(int $clientId, float $amount, int $invoiceId): void
    {
        $this->write('TOPUP', $clientId, "Top-up of {$amount} via invoice #{$invoiceId}");
        logActivity("Wallet TOPUP | client={$clientId} | amount={$amount} | invoice={$invoiceId}");
    }

    public function logServicePayment(int $clientId, float $amount, int $invoiceId, bool $partial = false): void
    {
        $tag = $partial ? 'PARTIAL_PAYMENT' : 'SERVICE_PAYMENT';
        $this->write($tag, $clientId, "Invoice #{$invoiceId} | wallet_used={$amount} | partial=" . ($partial ? 'yes' : 'no'));
        logActivity("Wallet {$tag} | client={$clientId} | amount={$amount} | invoice={$invoiceId}");
    }

    public function logHourlyBilling(int $clientId, int $serviceId, float $amount, string $status, string $notes = ''): void
    {
        $this->write('HOURLY_BILLING', $clientId, "service={$serviceId} | amount={$amount} | status={$status} | {$notes}");
        logActivity("Wallet HOURLY_BILLING | client={$clientId} | service={$serviceId} | amount={$amount} | status={$status}");
    }

    public function logAdminAdjustment(int $clientId, float $amount, string $type, string $adminUser, string $description): void
    {
        $this->write('ADMIN_ADJUSTMENT', $clientId, "type={$type} | amount={$amount} | admin={$adminUser} | {$description}");
        logActivity("Wallet ADMIN_ADJUSTMENT | client={$clientId} | type={$type} | amount={$amount} | admin={$adminUser}");
    }

    public function logRefund(int $clientId, float $amount, int $invoiceId, string $reason = ''): void
    {
        $this->write('REFUND', $clientId, "amount={$amount} | invoice={$invoiceId} | reason={$reason}");
        logActivity("Wallet REFUND | client={$clientId} | amount={$amount} | invoice={$invoiceId}");
    }

    public function logError(string $context, string $message, array $data = []): void
    {
        $dataStr = $data ? json_encode($data) : '';
        $this->write('ERROR', 0, "[{$context}] {$message} {$dataStr}");
        logActivity("Wallet ERROR | context={$context} | {$message}");
    }

    public function logSuspension(int $clientId, int $serviceId, string $reason): void
    {
        $this->write('SUSPEND', $clientId, "service={$serviceId} | reason={$reason}");
        logActivity("Wallet SUSPEND | client={$clientId} | service={$serviceId} | reason={$reason}");
    }

    // ---------------------------------------------------------------------------
    // Internal
    // ---------------------------------------------------------------------------

    private function write(string $level, int $clientId, string $message): void
    {
        $line = sprintf(
            "[%s] [%s] client=%d | %s\n",
            date('Y-m-d H:i:s'),
            str_pad($level, 20),
            $clientId,
            $message
        );

        file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
    }

    // ---------------------------------------------------------------------------
    // Log retrieval for admin (reads from DB, not log file)
    // ---------------------------------------------------------------------------

    public function getTransactions(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $query = Capsule::table('mod_wallet_transactions as t')
            ->join('tblclients as c', 'c.id', '=', 't.client_id')
            ->select('t.*', Capsule::raw("CONCAT(c.firstname,' ',c.lastname) as client_name"), 'c.email')
            ->orderBy('t.id', 'desc');

        if (!empty($filters['client_id'])) {
            $query->where('t.client_id', (int) $filters['client_id']);
        }
        if (!empty($filters['source'])) {
            $query->where('t.source', $filters['source']);
        }
        if (!empty($filters['type'])) {
            $query->where('t.type', $filters['type']);
        }
        if (!empty($filters['date_from'])) {
            $query->where('t.created_at', '>=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $query->where('t.created_at', '<=', $filters['date_to'] . ' 23:59:59');
        }

        $total = $query->count();
        $rows  = $query->offset($offset)->limit($limit)->get();

        return ['total' => $total, 'rows' => $rows];
    }

    public function getHourlyBillingLog(array $filters = [], int $limit = 100): array
    {
        $query = Capsule::table('mod_wallet_hourly_log as l')
            ->join('tblhosting as h', 'h.id', '=', 'l.service_id')
            ->join('tblclients as c', 'c.id', '=', 'l.client_id')
            ->select('l.*', 'h.domain', Capsule::raw("CONCAT(c.firstname,' ',c.lastname) as client_name"))
            ->orderBy('l.billed_at', 'desc')
            ->limit($limit);

        if (!empty($filters['client_id'])) $query->where('l.client_id', $filters['client_id']);
        if (!empty($filters['service_id'])) $query->where('l.service_id', $filters['service_id']);
        if (!empty($filters['status'])) $query->where('l.status', $filters['status']);

        return $query->get()->all();
    }
}
