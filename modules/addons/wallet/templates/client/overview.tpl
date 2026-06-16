{* Wallet Overview - Client Area *}
{if $language == "persian"}
<div dir="rtl" style="text-align:right">
{/if}

<div class="row">
    <div class="col-md-4">
        <div class="panel panel-primary">
            <div class="panel-heading">
                <h3 class="panel-title"><i class="fa fa-wallet"></i> {$lang.wallet}</h3>
            </div>
            <div class="panel-body text-center">
                <h2 style="color:#1a73e8;margin:0">{$wallet->balance|string_format:"%.2f"}</h2>
                <p class="text-muted">{$lang.current_balance}</p>
                <a href="{$modulelink}&action=topup" class="btn btn-success btn-block">
                    <i class="fa fa-plus"></i> {$lang.topup_wallet}
                </a>
                <a href="{$modulelink}&action=transactions" class="btn btn-default btn-block" style="margin-top:5px">
                    <i class="fa fa-history"></i> {$lang.transaction_history}
                </a>
            </div>
        </div>
    </div>

    <div class="col-md-8">
        {* Recent transactions *}
        <div class="panel panel-default">
            <div class="panel-heading">
                <h3 class="panel-title">{$lang.recent_transactions}</h3>
            </div>
            <div class="panel-body">
                {if $recent_tx|@count > 0}
                <table class="table table-striped table-condensed">
                    <thead>
                        <tr>
                            <th>{$lang.date}</th>
                            <th>{$lang.amount}</th>
                            <th>{$lang.type}</th>
                            <th>{$lang.source}</th>
                        </tr>
                    </thead>
                    <tbody>
                    {foreach $recent_tx as $tx}
                        <tr>
                            <td>{$tx->created_at}</td>
                            <td>
                                {if $tx->type == 'credit'}
                                    <span class="text-success">+{$tx->amount|string_format:"%.2f"}</span>
                                {else}
                                    <span class="text-danger">-{$tx->amount|string_format:"%.2f"}</span>
                                {/if}
                            </td>
                            <td>
                                {if $tx->type == 'credit'}
                                    <span class="label label-success">{$lang.credit}</span>
                                {else}
                                    <span class="label label-danger">{$lang.debit}</span>
                                {/if}
                            </td>
                            <td>{$lang["source_{$tx->source}"]|default:$tx->source}</td>
                        </tr>
                    {/foreach}
                    </tbody>
                </table>
                <a href="{$modulelink}&action=transactions">{$lang.transaction_history} &rarr;</a>
                {else}
                <p class="text-muted">{$lang.no_transactions}</p>
                {/if}
            </div>
        </div>

        {* Hourly services *}
        {if $hourly_services|@count > 0}
        <div class="panel panel-info">
            <div class="panel-heading">
                <h3 class="panel-title"><i class="fa fa-clock"></i> {$lang.active_hourly_services}</h3>
            </div>
            <div class="panel-body">
                <table class="table table-condensed">
                    <thead>
                        <tr>
                            <th>{$lang.domain}</th>
                            <th>{$lang.hourly_price}</th>
                            <th>{$lang.last_billed}</th>
                        </tr>
                    </thead>
                    <tbody>
                    {foreach $hourly_services as $hs}
                        <tr>
                            <td>{$hs->domain}</td>
                            <td>{$hs->hourly_price|string_format:"%.4f"}/hr</td>
                            <td>{$hs->last_billed_at|default:"—"}</td>
                        </tr>
                    {/foreach}
                    </tbody>
                </table>
            </div>
        </div>
        {/if}
    </div>
</div>

{if $language == "persian"}
</div>
{/if}
