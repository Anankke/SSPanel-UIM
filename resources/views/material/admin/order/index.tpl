{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">订单列表</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <button class="btn btn-brand" type="button" data-toggle="modal"
                                data-target="#search-gateway"><span class="icon">search</span>&nbsp;查找</button>
                    </div>
                    {include file='table.tpl'}
                </div>
            </div>
        </section>
    </div>
</main>

<dialog class="modal-dialog" id="search-gateway">
    <div class="modal-content">
        <div class="modal-heading">
            <a class="modal-close" data-dismiss="modal">×</a>
            <h2 class="modal-title">查找订单</h2>
        </div>
        <div class="modal-inner">
            <div class="form-group form-group-label">
                <label class="floating-label" for="gateway_order_id">网关订单号</label>
                <input class="form-control maxwidth-edit" id="gateway_order_id" type="text">
            </div>
        </div>
        <div class="modal-footer">
            <p class="text-right">
                <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                <button class="btn btn-flat btn-brand-accent" data-dismiss="modal" id="create-button" type="button"
                        hx-post="/admin/order/search" hx-swap="none"
                        hx-vals='js:{
                            gateway_order_id: document.getElementById("gateway_order_id").value
                        }'>查找</button>
            </p>
        </div>
    </div>
</dialog>

{include file='admin/footer.tpl'}

{include file='datatable.tpl'}

<script>
    tableConfig.serverSide = true;
    tableConfig.ajax = {
        url: '/admin/order/ajax',
        type: 'POST',
        dataSrc: 'orders.data'
    };
    tableConfig.order = [
        [1, 'desc']
    ];
    tableConfig.columnDefs = [
        {
            targets: [0],
            orderable: false
        }
    ];

    const table = $('#data-table').DataTable(tableConfig);
    const reloadTable = () => table.ajax.reload(null, false);

    function deleteOrder(order_id) {
        confirmNotice('确定删除此订单？', () => request('DELETE', '/admin/order/' + order_id, {}, reloadTable));
    }

    function cancelOrder(order_id) {
        confirmNotice('确定取消此订单？如果关联账单已支付，将会退款至用户余额。', () => request('POST', '/admin/order/' + order_id + '/cancel', {}, reloadTable));
    }
</script>
