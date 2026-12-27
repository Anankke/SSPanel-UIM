{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">账单 #{$invoice->id}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">基本信息</p>
                        <dl class="detail-list">
                            <dt>提交用户</dt>
                            <dd>{$invoice->user_id}</dd>
                            <dt>关联订单 ID</dt>
                            <dd>{$invoice->order_id}</dd>
                            <dt>账单金额</dt>
                            <dd>{$invoice->price}</dd>
                            <dt>账单状态</dt>
                            <dd>{$invoice->status_text}</dd>
                            <dt>创建时间</dt>
                            <dd>{$invoice->create_time}</dd>
                            <dt>更新时间</dt>
                            <dd>{$invoice->update_time}</dd>
                            <dt>支付时间</dt>
                            <dd>{$invoice->pay_time}</dd>
                            {if $paylist}
                                <dt>支付网关单号</dt>
                                <dd>{$paylist->tradeno}</dd>
                            {/if}
                        </dl>
                        {if $invoice->status === 'unpaid'}
                            <button class="btn btn-brand" id="mark-paid" type="button"><span class="icon">check</span>&nbsp;标记为支付</button>
                        {/if}
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">账单详情</p>
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <tr>
                                    <th>名称</th>
                                    <th>价格</th>
                                </tr>
                                {foreach $invoice_content as $invoice_content_detail}
                                    <tr>
                                        <td>{$invoice_content_detail->name}</td>
                                        <td>{$invoice_content_detail->price}</td>
                                    </tr>
                                {/foreach}
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

{if $invoice->status === 'unpaid'}
    <script>
        document.getElementById('mark-paid').addEventListener('click', function () {
            confirmNotice('确认将此账单标记为支付？', () => request('POST', '/admin/invoice/{$invoice->id}/mark_paid', {}));
        });
    </script>
{/if}
