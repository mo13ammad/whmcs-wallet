{* Wallet Top-up Page - Client Area *}
{if $language == "persian"}
<div dir="rtl" style="text-align:right">
{/if}

<div class="row">
    <div class="col-md-6 col-md-offset-3">
        <div class="panel panel-primary">
            <div class="panel-heading">
                <h3 class="panel-title"><i class="fa fa-plus-circle"></i> {$lang.topup_wallet}</h3>
            </div>
            <div class="panel-body">

                {if isset($error)}
                <div class="alert alert-danger">{$error}</div>
                {/if}

                <div class="alert alert-info">
                    <i class="fa fa-info-circle"></i> {$lang.topup_info}
                </div>

                <p>
                    {$lang.wallet_balance}:
                    <strong class="text-primary">{$wallet->balance|string_format:"%.2f"}</strong>
                </p>

                <form method="post" action="{$modulelink}&action=topup">
                    <div class="form-group">
                        <label for="topup_amount">{$lang.topup_amount}</label>
                        <div class="input-group">
                            <span class="input-group-addon">
                                {if $language == "persian"}تومان{else}${/if}
                            </span>
                            <input
                                type="number"
                                id="topup_amount"
                                name="topup_amount"
                                class="form-control"
                                min="1"
                                step="0.01"
                                placeholder="0.00"
                                required
                                autofocus
                            >
                        </div>
                    </div>

                    {* Quick amount buttons *}
                    <div class="form-group">
                        <div class="btn-group" role="group">
                            {foreach [10, 20, 50, 100] as $preset}
                            <button type="button" class="btn btn-default btn-sm"
                                onclick="document.getElementById('topup_amount').value='{$preset}'">
                                {$preset}
                            </button>
                            {/foreach}
                        </div>
                    </div>

                    <button type="submit" class="btn btn-success btn-block btn-lg">
                        <i class="fa fa-arrow-right"></i> {$lang.topup_submit}
                    </button>
                </form>

                <div style="margin-top:15px">
                    <a href="{$modulelink}" class="text-muted">
                        <i class="fa fa-arrow-left"></i> {$lang.back}
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

{if $language == "persian"}
</div>
{/if}
