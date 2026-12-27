{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">订单 #{$order->id}</h1>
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
                            <dd>{$order->user_id}</dd>
                            <dt>商品 ID</dt>
                            <dd>{$order->product_id}</dd>
                            <dt>商品类型</dt>
                            <dd>{$order->product_type_text}</dd>
                            <dt>商品名称</dt>
                            <dd>{$order->product_name}</dd>
                            <dt>订单优惠码</dt>
                            <dd>{$order->coupon}</dd>
                            <dt>订单金额</dt>
                            <dd>{$order->price}</dd>
                            <dt>订单状态</dt>
                            <dd>{$order->status_text}</dd>
                            <dt>创建时间</dt>
                            <dd>{$order->create_time}</dd>
                            <dt>更新时间</dt>
                            <dd>{$order->update_time}</dd>
                        </dl>
                        <div class="button-row">
                            <a class="btn btn-brand" href="/admin/user/{$order->user_id}/edit"><span class="icon">person</span>&nbsp;查看关联用户</a>
                            <a class="btn btn-brand" href="/admin/invoice/{$invoice->id}/view"><span class="icon">receipt</span>&nbsp;查看关联账单</a>
                            {if $order->status === 'pending_payment'}
                                <button class="btn btn-red" id="cancel-order" type="button"><span class="icon">close</span>&nbsp;取消订单</button>
                            {/if}
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">商品内容</p>
                        <dl class="detail-list">
                            {if $order->product_type === 'tabp' || $order->product_type === 'time'}
                                <dt>商品时长（天）</dt>
                                <dd>{$order->content->time}</dd>
                                <dt>等级时长（天）</dt>
                                <dd>{$order->content->class_time}</dd>
                                <dt>等级</dt>
                                <dd>{$order->content->class}</dd>
                            {/if}
                            {if $order->product_type === 'tabp' || $order->product_type === 'bandwidth'}
                                <dt>可用流量（GB）</dt>
                                <dd>{$order->content->bandwidth}</dd>
                            {/if}
                            {if $order->product_type === 'tabp' || $order->product_type === 'time'}
                                <dt>用户分组</dt>
                                <dd>{$order->content->node_group}</dd>
                                <dt>速率限制（Mbps）</dt>
                                <dd>{if $order->content->speed_limit === 0}不限制{else}{$order->content->speed_limit}{/if}</dd>
                                <dt>同时连接 IP 限制</dt>
                                <dd>{if $order->content->ip_limit === 0}不限制{else}{$order->content->ip_limit}{/if}</dd>
                            {/if}
                        </dl>
                    </div>
                </div>
            </div>
            {if $refund !== null || $no_refund !== '' || $order->status === 'refunded'}
                <div class="card">
                    <div class="card-main">
                        <div class="card-inner">
                            <p class="card-heading">退款</p>
                            {include file='order_refund.tpl'}
                        </div>
                    </div>
                </div>
            {/if}
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">关联账单</p>
                        <dl class="detail-list">
                            <dt>账单金额</dt>
                            <dd>{$invoice->price}</dd>
                            <dt>账单状态</dt>
                            <dd>{$invoice->status}</dd>
                            <dt>创建时间</dt>
                            <dd>{$invoice->create_time}</dd>
                            <dt>更新时间</dt>
                            <dd>{$invoice->update_time}</dd>
                            <dt>支付时间</dt>
                            <dd>{$invoice->pay_time}</dd>
                        </dl>
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <tr>
                                    <th>名称</th>
                                    <th>价格</th>
                                </tr>
                                {foreach $invoice->content as $invoice_content}
                                    <tr>
                                        <td>{$invoice_content->name}</td>
                                        <td>{$invoice_content->price}</td>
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

{if $order->status === 'pending_payment'}
    <script>
        document.getElementById('cancel-order').addEventListener('click', function () {
            confirmNotice('确认取消此订单？', () => request('POST', '/admin/order/{$order->id}/cancel', {}));
        });
    </script>
{/if}
