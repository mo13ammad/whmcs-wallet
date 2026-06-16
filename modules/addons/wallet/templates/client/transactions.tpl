{* Transaction History - Client Area *}
{if $language == "persian"}
<div dir="rtl" style="text-align:right">
{/if}

<div class="panel panel-default">
    <div class="panel-heading">
        <div class="row">
            <div class="col-sm-8">
                <h3 class="panel-title"><i class="fa fa-history"></i> {$lang.transaction_history}</h3>
            </div>
            <div class="col-sm-4 text-right">
                <a href="{$modulelink}" class="btn btn-default btn-xs">
                    <i class="fa fa-arrow-left"></i> {$lang.back}
                </a>
            </div>
        </div>
    </div>
    <div class="panel-body">
        {if $transactions|@count > 0}

        <div class="table-responsive">
            <table class="table table-striped table-hover">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>{$lang.date}</th>
                        <th>{$lang.amount}</th>
                        <th>{$lang.type}</th>
                        <th>{$lang.source}</th>
                        <th>{$lang.description}</th>
                        <th>{$lang.balance_after}</th>
                    </tr>
                </thead>
                <tbody>
                {foreach $transactions as $tx}
                    <tr>
                        <td class="text-muted">{$tx->id}</td>
                        <td><small>{$tx->created_at}</small></td>
                        <td>
                            {if $tx->type == 'credit'}
                                <strong class="text-success">+{$tx->amount|string_format:"%.2f"}</strong>
                            {else}
                                <strong class="text-danger">-{$tx->amount|string_format:"%.2f"}</strong>
                            {/if}
                        </td>
                        <td>
                            {if $tx->type == 'credit'}
                                <span class="label label-success">{$lang.credit}</span>
                            {else}
                                <span class="label label-danger">{$lang.debit}</span>
                            {/if}
                        </td>
                        <td><small>{$lang["source_{$tx->source}"]|default:$tx->source}</small></td>
                        <td><small class="text-muted">{$tx->description|truncate:60}</small></td>
                        <td>{$tx->balance_after|string_format:"%.2f"}</td>
                    </tr>
                {/foreach}
                </tbody>
            </table>
        </div>

        {* Pagination *}
        {if $total > $per_page}
        {assign var="total_pages" value=ceil($total/$per_page)}
        <nav>
            <ul class="pagination pagination-sm">
                {if $page > 1}
                <li><a href="{$modulelink}&action=transactions&page={$page-1}">&laquo; {$lang.prev}</a></li>
                {/if}
                {for $p=1 to $total_pages}
                <li class="{if $p == $page}active{/if}">
                    <a href="{$modulelink}&action=transactions&page={$p}">{$p}</a>
                </li>
                {/for}
                {if $page < $total_pages}
                <li><a href="{$modulelink}&action=transactions&page={$page+1}">{$lang.next} &raquo;</a></li>
                {/if}
            </ul>
        </nav>
        {/if}

        {else}
        <p class="text-center text-muted" style="padding:40px">
            <i class="fa fa-inbox fa-3x"></i><br><br>
            {$lang.no_transactions}
        </p>
        {/if}
    </div>
</div>

{if $language == "persian"}
</div>
{/if}
