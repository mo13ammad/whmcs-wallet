<?php
namespace Wallet;

use WHMCS\Database\Capsule;

/**
 * Hourly billing engine for wallet-based time-billed services.
 * Run every hour via WHMCS cron or a system cron job.
 */
class HourlyBilling
{
    private WalletManager     $wallet;
    private TransactionLogger $logger;

    public function __construct()
    {
        $this->wallet = new WalletManager();
        $this->logger = new TransactionLogger();
    }

    // ---------------------------------------------------------------------------
    // Main billing cycle – processes all active hourly services
    // ---------------------------------------------------------------------------

    public function runBillingCycle(): array
    {
        $stats = ['processed' => 0, 'success' => 0, 'insufficient' => 0, 'errors' => 0];

        $services = Capsule::table('mod_wallet_hourly_services as hs')
            ->join('tblhosting as h', 'h.id', '=', 'hs.service_id')
            ->where('hs.is_active', 1)
            ->where('h.domainstatus', 'Active')
            ->select(
                'hs.id as hs_id',
                'hs.service_id',
                'hs.hourly_price',
                'hs.min_balance_percent',
                'hs.last_billed_at',
                'h.userid as client_id',
                'h.domain',
                'h.amount as monthly_amount'
            )
            ->get();

        foreach ($services as $service) {
            $stats['processed']++;
            $result = $this->billService($service);

            if ($result['status'] === 'success') {
                $stats['success']++;
            } elseif ($result['status'] === 'insufficient_funds') {
                $stats['insufficient']++;
            } else {
                $stats['errors']++;
            }
        }

        logActivity("Wallet HourlyBilling: cycle complete | processed={$stats['processed']} success={$stats['success']} insufficient={$stats['insufficient']} errors={$stats['errors']}");

        return $stats;
    }

    // ---------------------------------------------------------------------------
    // Bill a single service
    // ---------------------------------------------------------------------------

    private function billService(object $service): array
    {
        $clientId    = (int) $service->client_id;
        $serviceId   = (int) $service->service_id;
        $hourlyPrice = (float) $service->hourly_price;

        // Minimum balance check before each billing cycle
        $minCheck = $this->wallet->hasMinimumBalanceForHourlyService($clientId, $serviceId);
        $balance  = $minCheck['balance'];

        if (!$minCheck['allowed']) {
            // Insufficient minimum balance → suspend service
            $this->suspendServiceForLowBalance($clientId, $serviceId, $balance, $minCheck['required']);

            $logData = [
                'service_id'     => $serviceId,
                'client_id'      => $clientId,
                'amount_charged' => 0,
                'balance_before' => $balance,
                'balance_after'  => $balance,
                'status'         => 'insufficient_funds',
                'notes'          => "Min required: {$minCheck['required']} | Has: {$balance} | Service suspended",
                'billed_at'      => date('Y-m-d H:i:s'),
            ];
            Capsule::table('mod_wallet_hourly_log')->insert($logData);
            $this->logger->logHourlyBilling($clientId, $serviceId, 0, 'insufficient_funds', "suspended - min not met");

            return ['status' => 'insufficient_funds'];
        }

        // Check that we can cover at least this hour
        if ($balance < $hourlyPrice) {
            $this->suspendServiceForLowBalance($clientId, $serviceId, $balance, $hourlyPrice);

            $logData = [
                'service_id'     => $serviceId,
                'client_id'      => $clientId,
                'amount_charged' => 0,
                'balance_before' => $balance,
                'balance_after'  => $balance,
                'status'         => 'insufficient_funds',
                'notes'          => "Hourly price: {$hourlyPrice} | Balance: {$balance} | Service suspended",
                'billed_at'      => date('Y-m-d H:i:s'),
            ];
            Capsule::table('mod_wallet_hourly_log')->insert($logData);
            $this->logger->logHourlyBilling($clientId, $serviceId, 0, 'insufficient_funds', "balance < hourly price");

            return ['status' => 'insufficient_funds'];
        }

        // Deduct hourly charge
        $result = $this->wallet->adjustBalance(
            $clientId,
            $hourlyPrice,
            'debit',
            'hourly_billing',
            $serviceId,
            "Hourly charge for service #{$serviceId} ({$service->domain}) / کسر ساعتی سرویس",
            '',
            '',
            'service'
        );

        if (!$result['success']) {
            $logData = [
                'service_id'     => $serviceId,
                'client_id'      => $clientId,
                'amount_charged' => 0,
                'balance_before' => $balance,
                'balance_after'  => $balance,
                'status'         => 'error',
                'notes'          => $result['error'] ?? 'Unknown error',
                'billed_at'      => date('Y-m-d H:i:s'),
            ];
            Capsule::table('mod_wallet_hourly_log')->insert($logData);
            $this->logger->logError('HourlyBilling', $result['error'] ?? 'debit failed', ['service_id' => $serviceId]);

            return ['status' => 'error', 'error' => $result['error']];
        }

        // Log success
        $logData = [
            'service_id'     => $serviceId,
            'client_id'      => $clientId,
            'amount_charged' => $hourlyPrice,
            'balance_before' => $result['balance_before'],
            'balance_after'  => $result['balance_after'],
            'status'         => 'success',
            'notes'          => null,
            'billed_at'      => date('Y-m-d H:i:s'),
        ];
        Capsule::table('mod_wallet_hourly_log')->insert($logData);

        // Update last_billed_at
        Capsule::table('mod_wallet_hourly_services')
            ->where('service_id', $serviceId)
            ->update(['last_billed_at' => date('Y-m-d H:i:s')]);

        $this->logger->logHourlyBilling($clientId, $serviceId, $hourlyPrice, 'success');

        return ['status' => 'success'];
    }

    // ---------------------------------------------------------------------------
    // Suspension when balance is insufficient
    // ---------------------------------------------------------------------------

    private function suspendServiceForLowBalance(int $clientId, int $serviceId, float $balance, float $required): void
    {
        $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
        if (!$service || $service->domainstatus !== 'Active') {
            return;
        }

        // Suspend via WHMCS API
        $result = localAPI('SuspendModule', [
            'accountid' => $serviceId,
            'suspendreason' => "Wallet balance ({$balance}) below required ({$required}). / موجودی کیف پول کافی نیست.",
        ]);

        $this->logger->logSuspension($clientId, $serviceId, "balance={$balance} required={$required}");

        // Notify client
        sendMessage('Service Suspended', $clientId, [
            'service_domain'   => $service->domain,
            'wallet_balance'   => number_format($balance, 2),
            'required_balance' => number_format($required, 2),
        ]);
    }

    // ---------------------------------------------------------------------------
    // Register / unregister a service as hourly
    // ---------------------------------------------------------------------------

    public function registerService(int $serviceId, float $hourlyPrice, float $minBalancePercent = 0): bool
    {
        $globalPercent = (float) (Capsule::table('tbladdonmodules')
            ->where('module', 'wallet')
            ->where('setting', 'min_balance_percent')
            ->value('value') ?? 20);

        $existing = Capsule::table('mod_wallet_hourly_services')->where('service_id', $serviceId)->first();

        $data = [
            'hourly_price'        => $hourlyPrice,
            'min_balance_percent' => $minBalancePercent > 0 ? $minBalancePercent : $globalPercent,
            'is_active'           => 1,
            'updated_at'          => date('Y-m-d H:i:s'),
        ];

        if ($existing) {
            Capsule::table('mod_wallet_hourly_services')->where('service_id', $serviceId)->update($data);
        } else {
            $data['service_id']  = $serviceId;
            $data['created_at']  = date('Y-m-d H:i:s');
            Capsule::table('mod_wallet_hourly_services')->insert($data);
        }

        logActivity("Wallet: Service #{$serviceId} registered as hourly at {$hourlyPrice}/hr");
        return true;
    }

    public function unregisterService(int $serviceId): bool
    {
        Capsule::table('mod_wallet_hourly_services')
            ->where('service_id', $serviceId)
            ->update(['is_active' => 0, 'updated_at' => date('Y-m-d H:i:s')]);

        logActivity("Wallet: Service #{$serviceId} unregistered from hourly billing");
        return true;
    }

    // ---------------------------------------------------------------------------
    // Stats for a specific service
    // ---------------------------------------------------------------------------

    public function getServiceBillingStats(int $serviceId): array
    {
        $totalCharged = (float) Capsule::table('mod_wallet_hourly_log')
            ->where('service_id', $serviceId)
            ->where('status', 'success')
            ->sum('amount_charged');

        $totalHours = (int) Capsule::table('mod_wallet_hourly_log')
            ->where('service_id', $serviceId)
            ->where('status', 'success')
            ->count();

        $lastBill = Capsule::table('mod_wallet_hourly_log')
            ->where('service_id', $serviceId)
            ->orderBy('billed_at', 'desc')
            ->first();

        return [
            'total_charged'  => $totalCharged,
            'total_hours'    => $totalHours,
            'last_billed_at' => $lastBill ? $lastBill->billed_at : null,
        ];
    }
}
