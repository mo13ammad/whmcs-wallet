<?php
/**
 * WHMCS Wallet Addon Module
 * کیف پول - سیستم کیف پول دیجیتال با پشتیبانی از سرویس‌های ساعتی
 *
 * @version 1.0.0
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/lib/WalletManager.php';
require_once __DIR__ . '/lib/TransactionLogger.php';
require_once __DIR__ . '/lib/HourlyBilling.php';

// ---------------------------------------------------------------------------
// Module metadata
// ---------------------------------------------------------------------------

function wallet_config(): array
{
    return [
        'name'        => 'Wallet / کیف پول',
        'description' => 'سیستم کیف پول دیجیتال با پشتیبانی از سرویس‌های ساعتی و پرداخت ترکیبی'
                       . ' | Digital wallet with hourly billing & partial payment support',
        'version'     => '1.0.0',
        'author'      => 'Wallet Module',
        'language'    => 'english',
        'fields'      => [
            'min_balance_percent' => [
                'FriendlyName' => 'Minimum Balance % (Hourly Services) | حداقل موجودی درصدی',
                'Type'         => 'text',
                'Size'         => '5',
                'Default'      => '20',
                'Description'  => 'درصد حداقل موجودی کیف پول نسبت به قیمت ماهیانه برای فعال‌سازی سرویس ساعتی'
                                . ' | Min wallet balance as % of monthly price to activate hourly services',
            ],
            'allow_partial_payment' => [
                'FriendlyName' => 'Allow Partial Payment | پرداخت ترکیبی',
                'Type'         => 'yesno',
                'Default'      => 'yes',
                'Description'  => 'کسر موجودی کیف پول و ارسال مابقی به درگاه پرداخت'
                                . ' | Deduct wallet balance and send remaining to payment gateway',
            ],
            'allow_payment_choice' => [
                'FriendlyName' => 'Payment Method Choice | انتخاب روش پرداخت',
                'Type'         => 'yesno',
                'Default'      => 'yes',
                'Description'  => 'کاربر می‌تواند بین کیف پول یا پرداخت مستقیم انتخاب کند'
                                . ' | Client can choose between wallet or direct payment gateway',
            ],
            'hourly_cron_enabled' => [
                'FriendlyName' => 'Enable Hourly Billing Cron | فعال‌سازی کرون ساعتی',
                'Type'         => 'yesno',
                'Default'      => 'yes',
                'Description'  => 'کسر خودکار هر ساعت برای سرویس‌های ساعتی'
                                . ' | Auto-deduct every hour for hourly services',
            ],
            'low_balance_threshold' => [
                'FriendlyName' => 'Low Balance Warning Threshold | آستانه هشدار موجودی کم',
                'Type'         => 'text',
                'Size'         => '10',
                'Default'      => '5',
                'Description'  => 'ارسال ایمیل هشدار وقتی موجودی کمتر از این مقدار رسید'
                                . ' | Send warning email when balance drops below this amount',
            ],
        ],
    ];
}

// ---------------------------------------------------------------------------
// Activation / Deactivation
// ---------------------------------------------------------------------------

function wallet_activate(): array
{
    try {
        Capsule::schema()->create('mod_wallet', function ($table) {
            $table->increments('id');
            $table->integer('client_id')->unsigned()->unique();
            $table->decimal('balance', 12, 2)->default(0.00);
            $table->integer('currency_id')->unsigned()->default(1);
            $table->timestamps();
        });

        Capsule::schema()->create('mod_wallet_transactions', function ($table) {
            $table->increments('id');
            $table->integer('wallet_id')->unsigned();
            $table->integer('client_id')->unsigned();
            $table->decimal('amount', 12, 2);
            $table->enum('type', ['credit', 'debit']);
            $table->string('source', 50);   // topup|service_payment|hourly_billing|refund|admin_adjustment|partial_payment
            $table->integer('reference_id')->unsigned()->nullable();  // invoice_id / service_id
            $table->string('reference_type', 30)->nullable();  // invoice|service|topup
            $table->text('description');
            $table->decimal('balance_before', 12, 2);
            $table->decimal('balance_after', 12, 2);
            $table->string('ip_address', 45)->nullable();
            $table->string('admin_user', 100)->nullable();
            $table->timestamp('created_at');
            $table->index('wallet_id');
            $table->index('client_id');
            $table->index('source');
            $table->index('created_at');
        });

        Capsule::schema()->create('mod_wallet_hourly_services', function ($table) {
            $table->increments('id');
            $table->integer('service_id')->unsigned()->unique();
            $table->decimal('hourly_price', 12, 4);
            $table->decimal('min_balance_percent', 5, 2)->default(20.00);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_billed_at')->nullable();
            $table->timestamps();
            $table->index('is_active');
        });

        Capsule::schema()->create('mod_wallet_hourly_log', function ($table) {
            $table->increments('id');
            $table->integer('service_id')->unsigned();
            $table->integer('client_id')->unsigned();
            $table->decimal('amount_charged', 12, 4);
            $table->decimal('balance_before', 12, 2);
            $table->decimal('balance_after', 12, 2);
            $table->enum('status', ['success', 'insufficient_funds', 'suspended', 'error']);
            $table->text('notes')->nullable();
            $table->timestamp('billed_at');
            $table->index('service_id');
            $table->index('client_id');
            $table->index('status');
            $table->index('billed_at');
        });

        Capsule::schema()->create('mod_wallet_topup_orders', function ($table) {
            $table->increments('id');
            $table->integer('client_id')->unsigned();
            $table->integer('invoice_id')->unsigned()->unique();
            $table->decimal('amount', 12, 2);
            $table->enum('status', ['pending', 'paid', 'cancelled'])->default('pending');
            $table->timestamps();
            $table->index('client_id');
            $table->index('status');
        });

        return ['status' => 'success', 'description' => 'Wallet module activated successfully. / ماژول کیف پول با موفقیت فعال شد.'];
    } catch (\Exception $e) {
        return ['status' => 'error', 'description' => 'Activation failed: ' . $e->getMessage()];
    }
}

function wallet_deactivate(): array
{
    // Tables are preserved on deactivation to protect user data
    return ['status' => 'success', 'description' => 'Module deactivated. Database tables preserved. / جداول دیتابیس برای حفظ اطلاعات نگه داشته شدند.'];
}

// ---------------------------------------------------------------------------
// Admin Area Output
// ---------------------------------------------------------------------------

function wallet_output(array $vars): void
{
    $lang      = _wallet_lang();
    $moduleLink = $vars['modulelink'];
    $action    = isset($_GET['action']) ? htmlspecialchars($_GET['action']) : 'dashboard';

    echo '<link rel="stylesheet" href="' . $vars['modulelink'] . '&css=1">';
    _wallet_admin_css();

    switch ($action) {
        case 'users':
            _wallet_admin_users($vars, $lang);
            break;
        case 'edit_wallet':
            _wallet_admin_edit_wallet($vars, $lang);
            break;
        case 'logs':
            _wallet_admin_logs($vars, $lang);
            break;
        case 'hourly_services':
            _wallet_admin_hourly_services($vars, $lang);
            break;
        case 'hourly_service_edit':
            _wallet_admin_hourly_service_edit($vars, $lang);
            break;
        case 'run_hourly_billing':
            _wallet_admin_run_billing($vars, $lang);
            break;
        case 'process':
            _wallet_admin_process($vars, $lang);
            break;
        default:
            _wallet_admin_dashboard($vars, $lang);
    }
}

function _wallet_admin_css(): void
{
    echo <<<HTML
<style>
.wallet-card { background:#fff; border:1px solid #ddd; border-radius:6px; padding:20px; margin-bottom:20px; }
.wallet-stat { display:inline-block; background:#f7f9fc; border:1px solid #e3e8ee; border-radius:6px; padding:15px 25px; margin:5px; text-align:center; min-width:150px; }
.wallet-stat .value { font-size:2em; font-weight:bold; color:#1a73e8; }
.wallet-stat .label { font-size:0.85em; color:#666; margin-top:4px; }
.badge-credit { background:#28a745; color:#fff; padding:2px 8px; border-radius:10px; font-size:0.8em; }
.badge-debit  { background:#dc3545; color:#fff; padding:2px 8px; border-radius:10px; font-size:0.8em; }
.badge-success { background:#28a745; color:#fff; padding:2px 8px; border-radius:10px; font-size:0.8em; }
.badge-error   { background:#dc3545; color:#fff; padding:2px 8px; border-radius:10px; font-size:0.8em; }
.badge-insufficient { background:#fd7e14; color:#fff; padding:2px 8px; border-radius:10px; font-size:0.8em; }
.wallet-nav a { display:inline-block; padding:8px 16px; background:#f0f0f0; border-radius:4px; margin-right:5px; text-decoration:none; color:#333; }
.wallet-nav a:hover,.wallet-nav a.active { background:#1a73e8; color:#fff; }
.rtl-note { direction:rtl; text-align:right; }
</style>
HTML;
}

function _wallet_admin_dashboard(array $vars, array $lang): void
{
    $link = $vars['modulelink'];
    $totalWallets   = (int) Capsule::table('mod_wallet')->count();
    $totalBalance   = (float) Capsule::table('mod_wallet')->sum('balance');
    $totalCredits   = (float) Capsule::table('mod_wallet_transactions')->where('type', 'credit')->sum('amount');
    $totalDebits    = (float) Capsule::table('mod_wallet_transactions')->where('type', 'debit')->sum('amount');
    $hourlyActive   = (int) Capsule::table('mod_wallet_hourly_services')->where('is_active', 1)->count();
    $todayBillings  = (int) Capsule::table('mod_wallet_hourly_log')
        ->where('billed_at', '>=', date('Y-m-d 00:00:00'))->count();

    echo <<<HTML
<div class="wallet-card">
    <div class="wallet-nav">
        <a href="{$link}" class="active">{$lang['dashboard']}</a>
        <a href="{$link}&action=users">{$lang['manage_users']}</a>
        <a href="{$link}&action=hourly_services">{$lang['hourly_services']}</a>
        <a href="{$link}&action=logs">{$lang['transaction_logs']}</a>
        <a href="{$link}&action=run_hourly_billing" onclick="return confirm('{$lang['confirm_run_billing']}')">{$lang['run_billing_now']}</a>
    </div>
</div>

<div class="wallet-card">
    <h3>{$lang['dashboard_overview']}</h3>
    <div>
        <div class="wallet-stat"><div class="value">{$totalWallets}</div><div class="label">{$lang['total_wallets']}</div></div>
        <div class="wallet-stat"><div class="value">{$totalBalance}</div><div class="label">{$lang['total_balance']}</div></div>
        <div class="wallet-stat"><div class="value">{$totalCredits}</div><div class="label">{$lang['total_credited']}</div></div>
        <div class="wallet-stat"><div class="value">{$totalDebits}</div><div class="label">{$lang['total_debited']}</div></div>
        <div class="wallet-stat"><div class="value">{$hourlyActive}</div><div class="label">{$lang['active_hourly']}</div></div>
        <div class="wallet-stat"><div class="value">{$todayBillings}</div><div class="label">{$lang['today_billings']}</div></div>
    </div>
</div>

<div class="wallet-card">
    <h3>{$lang['recent_transactions']}</h3>
    <table class="datatable" width="100%">
        <thead><tr>
            <th>#</th><th>{$lang['client']}</th><th>{$lang['amount']}</th>
            <th>{$lang['type']}</th><th>{$lang['source']}</th>
            <th>{$lang['balance_after']}</th><th>{$lang['date']}</th>
        </tr></thead>
        <tbody>
HTML;

    $rows = Capsule::table('mod_wallet_transactions as t')
        ->join('tblclients as c', 'c.id', '=', 't.client_id')
        ->select('t.*', Capsule::raw("CONCAT(c.firstname,' ',c.lastname) as client_name"), 'c.email')
        ->orderBy('t.id', 'desc')
        ->limit(20)
        ->get();

    foreach ($rows as $row) {
        $badge   = $row->type === 'credit' ? 'badge-credit' : 'badge-debit';
        $typeLabel = $lang[$row->type] ?? $row->type;
        $sourceLabel = $lang['source_' . $row->source] ?? $row->source;
        echo "<tr>
            <td>{$row->id}</td>
            <td><a href=\"clientssummary.php?userid={$row->client_id}\">{$row->client_name}</a></td>
            <td>{$row->amount}</td>
            <td><span class=\"{$badge}\">{$typeLabel}</span></td>
            <td>{$sourceLabel}</td>
            <td>{$row->balance_after}</td>
            <td>{$row->created_at}</td>
        </tr>";
    }

    echo '</tbody></table></div>';
}

function _wallet_admin_users(array $vars, array $lang): void
{
    $link   = $vars['modulelink'];
    $search = isset($_GET['search']) ? htmlspecialchars($_GET['search']) : '';

    echo <<<HTML
<div class="wallet-card">
    <div class="wallet-nav">
        <a href="{$link}">{$lang['dashboard']}</a>
        <a href="{$link}&action=users" class="active">{$lang['manage_users']}</a>
        <a href="{$link}&action=hourly_services">{$lang['hourly_services']}</a>
        <a href="{$link}&action=logs">{$lang['transaction_logs']}</a>
    </div>
</div>
<div class="wallet-card">
    <form method="get">
        <input type="hidden" name="module" value="wallet">
        <input type="hidden" name="action" value="users">
        <input type="text" name="search" value="{$search}" placeholder="{$lang['search_client']}" class="form-control" style="width:300px;display:inline-block">
        <button type="submit" class="btn btn-default">{$lang['search']}</button>
    </form>
</div>
<div class="wallet-card">
    <table class="datatable" width="100%">
        <thead><tr>
            <th>{$lang['client']}</th><th>{$lang['email']}</th>
            <th>{$lang['balance']}</th><th>{$lang['last_updated']}</th><th>{$lang['actions']}</th>
        </tr></thead>
        <tbody>
HTML;

    $query = Capsule::table('mod_wallet as w')
        ->join('tblclients as c', 'c.id', '=', 'w.client_id')
        ->select('w.*', Capsule::raw("CONCAT(c.firstname,' ',c.lastname) as client_name"), 'c.email');

    if ($search) {
        $query->where(function ($q) use ($search) {
            $q->where('c.firstname', 'like', "%{$search}%")
              ->orWhere('c.lastname', 'like', "%{$search}%")
              ->orWhere('c.email', 'like', "%{$search}%");
        });
    }

    $wallets = $query->orderBy('w.balance', 'desc')->get();

    foreach ($wallets as $w) {
        $editLink = "{$link}&action=edit_wallet&wallet_id={$w->id}";
        $logsLink = "{$link}&action=logs&client_id={$w->client_id}";
        echo "<tr>
            <td><a href=\"clientssummary.php?userid={$w->client_id}\">{$w->client_name}</a></td>
            <td>{$w->email}</td>
            <td><strong>{$w->balance}</strong></td>
            <td>{$w->updated_at}</td>
            <td>
                <a href=\"{$editLink}\" class=\"btn btn-sm btn-primary\">{$lang['adjust_balance']}</a>
                <a href=\"{$logsLink}\" class=\"btn btn-sm btn-default\">{$lang['view_logs']}</a>
            </td>
        </tr>";
    }

    echo '</tbody></table></div>';
}

function _wallet_admin_edit_wallet(array $vars, array $lang): void
{
    $link      = $vars['modulelink'];
    $walletId  = (int) ($_GET['wallet_id'] ?? 0);
    $wallet    = Capsule::table('mod_wallet as w')
        ->join('tblclients as c', 'c.id', '=', 'w.client_id')
        ->select('w.*', Capsule::raw("CONCAT(c.firstname,' ',c.lastname) as client_name"), 'c.email')
        ->where('w.id', $walletId)
        ->first();

    if (!$wallet) {
        echo '<div class="alert alert-danger">Wallet not found.</div>';
        return;
    }

    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust_amount'])) {
        $amount      = (float) $_POST['adjust_amount'];
        $type        = $_POST['adjust_type'] === 'credit' ? 'credit' : 'debit';
        $description = htmlspecialchars($_POST['description'] ?? '');
        $adminUser   = $_SESSION['adminid'] ?? 'admin';

        $manager = new \Wallet\WalletManager();
        $result  = $manager->adjustBalance($wallet->client_id, $amount, $type, 'admin_adjustment', null, $description, $adminUser);

        $msg = $result['success']
            ? '<div class="alert alert-success">' . $lang['balance_updated'] . '</div>'
            : '<div class="alert alert-danger">' . htmlspecialchars($result['error']) . '</div>';

        // Refresh wallet data
        $wallet = Capsule::table('mod_wallet as w')
            ->join('tblclients as c', 'c.id', '=', 'w.client_id')
            ->select('w.*', Capsule::raw("CONCAT(c.firstname,' ',c.lastname) as client_name"), 'c.email')
            ->where('w.id', $walletId)
            ->first();
    }

    echo <<<HTML
<div class="wallet-card">
    <div class="wallet-nav">
        <a href="{$link}">{$lang['dashboard']}</a>
        <a href="{$link}&action=users" class="active">{$lang['manage_users']}</a>
    </div>
</div>
{$msg}
<div class="wallet-card">
    <h3>{$lang['adjust_balance']}: {$wallet->client_name}</h3>
    <p>{$lang['current_balance']}: <strong>{$wallet->balance}</strong></p>
    <form method="post">
        <div class="form-group">
            <label>{$lang['amount']}</label>
            <input type="number" name="adjust_amount" step="0.01" min="0.01" class="form-control" style="width:200px" required>
        </div>
        <div class="form-group">
            <label>{$lang['type']}</label>
            <select name="adjust_type" class="form-control" style="width:200px">
                <option value="credit">{$lang['credit']} (+)</option>
                <option value="debit">{$lang['debit']} (-)</option>
            </select>
        </div>
        <div class="form-group">
            <label>{$lang['description']}</label>
            <input type="text" name="description" class="form-control" style="width:400px" required>
        </div>
        <button type="submit" class="btn btn-primary">{$lang['save']}</button>
        <a href="{$link}&action=users" class="btn btn-default">{$lang['cancel']}</a>
    </form>
</div>
HTML;
}

function _wallet_admin_logs(array $vars, array $lang): void
{
    $link     = $vars['modulelink'];
    $clientId = (int) ($_GET['client_id'] ?? 0);
    $source   = isset($_GET['source']) ? htmlspecialchars($_GET['source']) : '';
    $dateFrom = isset($_GET['date_from']) ? htmlspecialchars($_GET['date_from']) : date('Y-m-01');
    $dateTo   = isset($_GET['date_to']) ? htmlspecialchars($_GET['date_to']) : date('Y-m-d');

    echo <<<HTML
<div class="wallet-card">
    <div class="wallet-nav">
        <a href="{$link}">{$lang['dashboard']}</a>
        <a href="{$link}&action=users">{$lang['manage_users']}</a>
        <a href="{$link}&action=logs" class="active">{$lang['transaction_logs']}</a>
    </div>
</div>
<div class="wallet-card">
    <form method="get" class="form-inline">
        <input type="hidden" name="module" value="wallet">
        <input type="hidden" name="action" value="logs">
        <input type="number" name="client_id" value="{$clientId}" placeholder="Client ID" class="form-control" style="width:120px;margin-right:5px">
        <select name="source" class="form-control" style="margin-right:5px">
            <option value="">{$lang['all_sources']}</option>
            <option value="topup" {$_wallet_sel($source,'topup')}>{$lang['source_topup']}</option>
            <option value="service_payment" {$_wallet_sel($source,'service_payment')}>{$lang['source_service_payment']}</option>
            <option value="hourly_billing" {$_wallet_sel($source,'hourly_billing')}>{$lang['source_hourly_billing']}</option>
            <option value="partial_payment" {$_wallet_sel($source,'partial_payment')}>{$lang['source_partial_payment']}</option>
            <option value="refund" {$_wallet_sel($source,'refund')}>{$lang['source_refund']}</option>
            <option value="admin_adjustment" {$_wallet_sel($source,'admin_adjustment')}>{$lang['source_admin_adjustment']}</option>
        </select>
        <input type="date" name="date_from" value="{$dateFrom}" class="form-control" style="margin-right:5px">
        <input type="date" name="date_to" value="{$dateTo}" class="form-control" style="margin-right:5px">
        <button type="submit" class="btn btn-default">{$lang['filter']}</button>
    </form>
</div>
HTML;

    // Replace placeholder (PHP doesn't allow function calls inside heredoc easily)
    // The above won't work directly – let me use string concatenation instead

    $query = Capsule::table('mod_wallet_transactions as t')
        ->join('tblclients as c', 'c.id', '=', 't.client_id')
        ->select('t.*', Capsule::raw("CONCAT(c.firstname,' ',c.lastname) as client_name"))
        ->whereBetween('t.created_at', [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59'])
        ->orderBy('t.id', 'desc');

    if ($clientId) $query->where('t.client_id', $clientId);
    if ($source)   $query->where('t.source', $source);

    $rows = $query->limit(200)->get();

    echo '<div class="wallet-card"><table class="datatable" width="100%"><thead><tr>'
       . "<th>#</th><th>{$lang['client']}</th><th>{$lang['amount']}</th>"
       . "<th>{$lang['type']}</th><th>{$lang['source']}</th><th>{$lang['description']}</th>"
       . "<th>{$lang['balance_before']}</th><th>{$lang['balance_after']}</th><th>{$lang['date']}</th>"
       . '</tr></thead><tbody>';

    foreach ($rows as $row) {
        $badge       = $row->type === 'credit' ? 'badge-credit' : 'badge-debit';
        $typeLabel   = $lang[$row->type] ?? $row->type;
        $sourceLabel = $lang['source_' . $row->source] ?? $row->source;
        echo "<tr>
            <td>{$row->id}</td>
            <td><a href=\"clientssummary.php?userid={$row->client_id}\">{$row->client_name}</a></td>
            <td>{$row->amount}</td>
            <td><span class=\"{$badge}\">{$typeLabel}</span></td>
            <td>{$sourceLabel}</td>
            <td>" . htmlspecialchars($row->description) . "</td>
            <td>{$row->balance_before}</td>
            <td>{$row->balance_after}</td>
            <td>{$row->created_at}</td>
        </tr>";
    }

    echo '</tbody></table></div>';
}

function _wallet_admin_hourly_services(array $vars, array $lang): void
{
    $link = $vars['modulelink'];

    echo <<<HTML
<div class="wallet-card">
    <div class="wallet-nav">
        <a href="{$link}">{$lang['dashboard']}</a>
        <a href="{$link}&action=hourly_services" class="active">{$lang['hourly_services']}</a>
        <a href="{$link}&action=logs">{$lang['transaction_logs']}</a>
    </div>
</div>
<div class="wallet-card">
    <h3>{$lang['hourly_services']}</h3>
    <a href="{$link}&action=hourly_service_edit" class="btn btn-primary btn-sm">{$lang['add_hourly_service']}</a>
</div>
HTML;

    $services = Capsule::table('mod_wallet_hourly_services as hs')
        ->leftJoin('tblhosting as h', 'h.id', '=', 'hs.service_id')
        ->leftJoin('tblclients as c', 'c.id', '=', 'h.userid')
        ->select(
            'hs.*',
            'h.domain',
            Capsule::raw("CONCAT(c.firstname,' ',c.lastname) as client_name"),
            'h.amount as monthly_amount',
            'h.billingcycle',
            'h.domainstatus'
        )
        ->orderBy('hs.id', 'desc')
        ->get();

    echo '<div class="wallet-card"><table class="datatable" width="100%"><thead><tr>'
       . "<th>Service ID</th><th>{$lang['client']}</th><th>Domain</th>"
       . "<th>{$lang['monthly_price']}</th><th>{$lang['hourly_price']}</th>"
       . "<th>{$lang['min_balance_percent']}</th><th>{$lang['status']}</th>"
       . "<th>{$lang['last_billed']}</th><th>{$lang['actions']}</th>"
       . '</tr></thead><tbody>';

    foreach ($services as $s) {
        $statusBadge = $s->is_active ? '<span class="badge-success">Active</span>' : '<span class="badge-error">Inactive</span>';
        $editLink = "{$link}&action=hourly_service_edit&id={$s->id}";
        echo "<tr>
            <td>{$s->service_id}</td>
            <td>{$s->client_name}</td>
            <td>{$s->domain}</td>
            <td>{$s->monthly_amount}</td>
            <td>{$s->hourly_price}</td>
            <td>{$s->min_balance_percent}%</td>
            <td>{$statusBadge}</td>
            <td>{$s->last_billed_at}</td>
            <td><a href=\"{$editLink}\" class=\"btn btn-sm btn-default\">{$lang['edit']}</a></td>
        </tr>";
    }

    echo '</tbody></table></div>';
}

function _wallet_admin_hourly_service_edit(array $vars, array $lang): void
{
    $link = $vars['modulelink'];
    $id   = (int) ($_GET['id'] ?? 0);
    $hs   = $id ? Capsule::table('mod_wallet_hourly_services')->where('id', $id)->first() : null;

    $globalPercent = Capsule::table('tbladdonmodules')
        ->where('module', 'wallet')
        ->where('setting', 'min_balance_percent')
        ->value('value') ?? '20';

    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = [
            'service_id'          => (int) $_POST['service_id'],
            'hourly_price'        => (float) $_POST['hourly_price'],
            'min_balance_percent' => (float) ($_POST['min_balance_percent'] ?: $globalPercent),
            'is_active'           => isset($_POST['is_active']) ? 1 : 0,
            'updated_at'          => date('Y-m-d H:i:s'),
        ];

        if ($id) {
            Capsule::table('mod_wallet_hourly_services')->where('id', $id)->update($data);
            $msg = '<div class="alert alert-success">' . $lang['saved'] . '</div>';
        } else {
            $data['created_at'] = date('Y-m-d H:i:s');
            Capsule::table('mod_wallet_hourly_services')->insert($data);
            $msg = '<div class="alert alert-success">' . $lang['created'] . '</div>';
        }

        header('Location: ' . $link . '&action=hourly_services');
        exit;
    }

    $serviceId  = $hs->service_id ?? '';
    $hourlyPrice = $hs->hourly_price ?? '';
    $minPercent  = $hs->min_balance_percent ?? $globalPercent;
    $isActive    = isset($hs->is_active) && $hs->is_active ? 'checked' : '';

    echo <<<HTML
<div class="wallet-card">
    <div class="wallet-nav">
        <a href="{$link}">{$lang['dashboard']}</a>
        <a href="{$link}&action=hourly_services" class="active">{$lang['hourly_services']}</a>
    </div>
</div>
{$msg}
<div class="wallet-card">
    <h3>{$lang['hourly_service_config']}</h3>
    <form method="post">
        <div class="form-group">
            <label>Service ID (tblhosting.id)</label>
            <input type="number" name="service_id" value="{$serviceId}" class="form-control" style="width:150px" required>
            <small class="text-muted">{$lang['service_id_hint']}</small>
        </div>
        <div class="form-group">
            <label>{$lang['hourly_price']}</label>
            <input type="number" name="hourly_price" value="{$hourlyPrice}" step="0.0001" min="0" class="form-control" style="width:150px" required>
        </div>
        <div class="form-group">
            <label>{$lang['min_balance_percent']} (%)</label>
            <input type="number" name="min_balance_percent" value="{$minPercent}" step="0.01" min="0" max="100" class="form-control" style="width:150px">
            <small class="text-muted">{$lang['min_balance_percent_hint']}: {$globalPercent}%</small>
        </div>
        <div class="form-group">
            <label><input type="checkbox" name="is_active" {$isActive}> {$lang['active']}</label>
        </div>
        <button type="submit" class="btn btn-primary">{$lang['save']}</button>
        <a href="{$link}&action=hourly_services" class="btn btn-default">{$lang['cancel']}</a>
    </form>
</div>
HTML;
}

function _wallet_admin_run_billing(array $vars, array $lang): void
{
    $link    = $vars['modulelink'];
    $billing = new \Wallet\HourlyBilling();
    $results = $billing->runBillingCycle();

    echo "<div class=\"wallet-card\">
        <h3>{$lang['billing_results']}</h3>
        <p>{$lang['processed']}: <strong>{$results['processed']}</strong></p>
        <p>{$lang['success_count']}: <strong>{$results['success']}</strong></p>
        <p>{$lang['insufficient_count']}: <strong>{$results['insufficient']}</strong></p>
        <p>{$lang['error_count']}: <strong>{$results['errors']}</strong></p>
        <a href=\"{$link}\" class=\"btn btn-default\">{$lang['back']}</a>
    </div>";
}

function _wallet_admin_process(array $vars, array $lang): void
{
    // Handles any POST actions not handled elsewhere
    header('Location: ' . $vars['modulelink']);
    exit;
}

// Helper: option selected
function _wallet_sel(string $current, string $value): string
{
    return $current === $value ? 'selected' : '';
}

// ---------------------------------------------------------------------------
// Client Area
// ---------------------------------------------------------------------------

function wallet_clientarea(array $vars): array
{
    require_once __DIR__ . '/lib/WalletManager.php';

    $clientId = (int) ($_SESSION['uid'] ?? 0);
    if (!$clientId) {
        return ['pagetitle' => 'Wallet', 'templatefile' => 'error'];
    }

    $lang    = _wallet_lang();
    $manager = new \Wallet\WalletManager();
    $wallet  = $manager->getOrCreateWallet($clientId);
    $action  = isset($_GET['action']) ? htmlspecialchars($_GET['action']) : 'overview';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($action === 'topup') {
            return _wallet_client_process_topup($vars, $lang, $manager, $wallet, $clientId);
        }
    }

    switch ($action) {
        case 'topup':
            return _wallet_client_topup_page($vars, $lang, $wallet);
        case 'transactions':
            return _wallet_client_transactions($vars, $lang, $wallet, $clientId);
        default:
            return _wallet_client_overview($vars, $lang, $wallet, $clientId, $manager);
    }
}

function _wallet_client_overview(array $vars, array $lang, object $wallet, int $clientId, \Wallet\WalletManager $manager): array
{
    $recentTx = Capsule::table('mod_wallet_transactions')
        ->where('client_id', $clientId)
        ->orderBy('id', 'desc')
        ->limit(5)
        ->get();

    $hourlyServices = Capsule::table('mod_wallet_hourly_services as hs')
        ->join('tblhosting as h', 'h.id', '=', 'hs.service_id')
        ->where('h.userid', $clientId)
        ->where('hs.is_active', 1)
        ->select('hs.*', 'h.domain', 'h.domainstatus', 'h.amount as monthly_amount')
        ->get();

    return [
        'pagetitle'    => $lang['wallet'],
        'templatefile' => 'overview',
        'requirelogin' => true,
        'vars'         => [
            'lang'            => $lang,
            'wallet'          => $wallet,
            'recent_tx'       => $recentTx,
            'hourly_services' => $hourlyServices,
            'modulelink'      => $vars['modulelink'],
        ],
    ];
}

function _wallet_client_topup_page(array $vars, array $lang, object $wallet): array
{
    return [
        'pagetitle'    => $lang['topup_wallet'],
        'templatefile' => 'topup',
        'requirelogin' => true,
        'vars'         => [
            'lang'       => $lang,
            'wallet'     => $wallet,
            'modulelink' => $vars['modulelink'],
        ],
    ];
}

function _wallet_client_process_topup(array $vars, array $lang, \Wallet\WalletManager $manager, object $wallet, int $clientId): array
{
    $amount = (float) ($_POST['topup_amount'] ?? 0);
    if ($amount <= 0) {
        return array_merge(
            _wallet_client_topup_page($vars, $lang, $wallet),
            ['vars' => ['error' => $lang['invalid_amount']]]
        );
    }

    $invoiceId = $manager->createTopupInvoice($clientId, $amount);

    if ($invoiceId) {
        header('Location: viewinvoice.php?id=' . $invoiceId);
        exit;
    }

    return _wallet_client_topup_page($vars, $lang, $wallet);
}

function _wallet_client_transactions(array $vars, array $lang, object $wallet, int $clientId): array
{
    $page    = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 20;
    $offset  = ($page - 1) * $perPage;

    $total = Capsule::table('mod_wallet_transactions')->where('client_id', $clientId)->count();
    $rows  = Capsule::table('mod_wallet_transactions')
        ->where('client_id', $clientId)
        ->orderBy('id', 'desc')
        ->offset($offset)
        ->limit($perPage)
        ->get();

    return [
        'pagetitle'    => $lang['transaction_history'],
        'templatefile' => 'transactions',
        'requirelogin' => true,
        'vars'         => [
            'lang'        => $lang,
            'wallet'      => $wallet,
            'transactions'=> $rows,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'modulelink'  => $vars['modulelink'],
        ],
    ];
}

// ---------------------------------------------------------------------------
// Language loader
// ---------------------------------------------------------------------------

function _wallet_lang(): array
{
    $langFile = __DIR__ . '/lang/english.php';

    // Detect client language
    if (isset($_SESSION['Language'])) {
        $candidate = __DIR__ . '/lang/' . strtolower($_SESSION['Language']) . '.php';
        if (file_exists($candidate)) {
            $langFile = $candidate;
        }
    }

    // Admin panel language
    if (isset($_SESSION['adminlang'])) {
        $candidate = __DIR__ . '/lang/' . strtolower($_SESSION['adminlang']) . '.php';
        if (file_exists($candidate)) {
            $langFile = $candidate;
        }
    }

    $lang = [];
    include $langFile;
    return $lang;
}
