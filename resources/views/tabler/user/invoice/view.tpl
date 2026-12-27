{include file='user/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title my-3">账单 #{$invoice->id}</span>
                    </h2>
                    <div class="page-pretitle">
                        <span class="home-subtitle">账单详情</span>
                    </div>
                </div>
                <div class="col-auto ms-auto d-print-none">
                    <div class="btn-list">
                        {if $invoice->status === 'unpaid' || $invoice->status === 'partially_paid'}
                            <button class="btn" type="button" hx-post="/user/order/{$invoice->order_id}/cancel" hx-swap="none"
                                    hx-confirm="{if $paid_part !== null}已经用余额付的 {$paid_part} 元会退回余额。{/if}确定要取消这个订单吗？">
                                取消订单
                            </button>
                        {/if}
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-cards">
                {if $invoice->status === 'unpaid' || $invoice->status === 'partially_paid'}
                <div class="col-sm-12 col-md-6 col-lg-9">
                {else}
                <div class="col-md-12">
                {/if}
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">基本信息</h3>
                        </div>
                        <div class="card-body">
                            <div class="datagrid">
                                <div class="datagrid-item">
                                    <div class="datagrid-title">订单ID</div>
                                    <div class="datagrid-content">{$invoice->order_id}</div>
                                </div>
                                <div class="datagrid-item">
                                    <div class="datagrid-title">订单金额</div>
                                    <div class="datagrid-content">{$invoice->price}</div>
                                </div>
                                <div class="datagrid-item">
                                    <div class="datagrid-title">订单状态</div>
                                    <div class="datagrid-content">{$invoice->status_text}</div>
                                </div>
                                <div class="datagrid-item">
                                    <div class="datagrid-title">创建时间</div>
                                    <div class="datagrid-content">{$invoice->create_time}</div>
                                </div>
                                <div class="datagrid-item">
                                    <div class="datagrid-title">更新时间</div>
                                    <div class="datagrid-content">{$invoice->update_time}</div>
                                </div>
                                <div class="datagrid-item">
                                    <div class="datagrid-title">支付时间</div>
                                    <div class="datagrid-content">{$invoice->pay_time}</div>
                                </div>
                                {if $paylist}
                                <div class="datagrid-item">
                                    <div class="datagrid-title">支付网关单号</div>
                                    <div class="datagrid-content">{$paylist->tradeno}</div>
                                </div>
                                {/if}
                            </div>
                        </div>
                    </div>
                    <div class="card my-3">
                        <div class="card-header">
                            <h3 class="card-title">账单详情</h3>
                        </div>
                        <div class="card-body">
                            <div class="table-responsive">
                                <table id="invoice_content_table" class="table table-vcenter card-table">
                                    <thead>
                                    <tr>
                                        <th>名称</th>
                                        <th>价格</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                        {foreach $invoice_content as $invoice_content_detail}
                                        <tr>
                                            <td>{$invoice_content_detail->name}</td>
                                            <td>{$invoice_content_detail->price}</td>
                                        </tr>
                                        {/foreach}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                {if $invoice->status === 'unpaid' || $invoice->status === 'partially_paid'}
                <div class="col-sm-12 col-md-6 col-lg-3">
                    <div class="card">
                        <ul class="nav nav-tabs nav-fill" data-bs-toggle="tabs">
                            {if $invoice->type !== 'topup'}
                            <li class="nav-item">
                                <a href="#balance" class="nav-link active" data-bs-toggle="tab">
                                    <i class="ti ti-coins icon"></i>
                                    &nbsp;余额支付
                                </a>
                            </li>
                            {/if}
                            {if count($payments) > 0}
                            <li class="nav-item">
                                <a href="#gateway" class="nav-link" data-bs-toggle="tab">
                                    <i class="ti ti-coin icon"></i>
                                    &nbsp;网关支付
                                </a>
                            </li>
                            {/if}
                        </ul>
                        <div class="card-body">
                            <div class="tab-content">
                                {if $invoice->type !== 'topup'}
                                <div class="tab-pane active show" id="balance">
                                    <div class="mb-3">
                                        当前账户可用余额：<code>{$user->money}</code> 元
                                    </div>
                                    {if $returned > 0}
                                        <div class="mb-3">
                                            付款后换掉现在的套餐，没用完的部分约 <code>{$returned}</code> 元，退进余额{if $missing === null && $rest > 0}，可以直接抵这张账单{/if}
                                        </div>
                                    {/if}
                                    <button class="btn btn-primary" type="button"{if $user->money <= 0 && $missing !== null} disabled{/if}
                                            hx-post="/user/invoice/pay_balance" hx-swap="none"
                                            hx-vals='js:{
                                                invoice_id: {$invoice->id},
                                                whole: {if $missing === null}1{else}0{/if},
                                            }'>
                                        {if $missing === null}
                                            用余额支付 {$invoice->price} 元
                                        {elseif $user->money > 0}
                                            先用余额抵 {$money} 元，还差 {$rest} 元
                                        {else}
                                            余额不足
                                        {/if}
                                    </button>
                                    {if $missing !== null}
                                        <small class="form-hint mt-2">{if $user->money > 0}剩下的没付完时可以取消订单，抵掉的退回余额。{/if}再<a href="/user/money">充值</a> {$missing} 元就能用余额一次付清</small>
                                    {/if}
                                </div>
                                {/if}
                                {if count($payments) > 0}
                                <div class="tab-pane show" id="gateway">
                                    {foreach from=$payments item=payment}
                                    <div class="mb-3">
                                        {$payment_name = $payment::_name()}
                                        {include file="../../gateway/$payment_name.tpl"}
                                    </div>
                                    {/foreach}
                                </div>
                                {/if}
                                {if $invoice->type === 'topup' && count($payments) === 0}
                                暂无可用支付方式
                                {/if}
                            </div>
                        </div>
                    </div>
                </div>
                {/if}
            </div>
        </div>
    </div>

    {include file='user/footer.tpl'}

    {if $awaits_payment}
        <script>watchInvoice({$invoice->id});</script>
    {/if}
