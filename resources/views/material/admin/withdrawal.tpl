{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">提现申请</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p>先自己打款，再在这里标记。</p>
                    </div>
                    {include file='table.tpl'}
                </div>
            </div>
        </section>
    </div>
</main>

<dialog class="modal-dialog modal-form" id="reject-dialog">
    <div class="modal-content">
        <div class="modal-heading">
            <a class="modal-close" data-dismiss="modal">×</a>
            <h2 class="modal-title">退回提现申请</h2>
        </div>
        <div class="modal-inner">
            <p>钱会退回用户的佣金，原因用户看得到。</p>
            <div class="form-group form-group-label">
                <label class="floating-label" for="reason">退回的原因</label>
                <textarea class="form-control maxwidth-edit" id="reason" rows="3"></textarea>
            </div>
        </div>
        <div class="modal-footer">
            <p class="text-right">
                <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                <button class="btn btn-flat btn-brand-accent" data-dismiss="modal" id="reject-button" type="button">退回</button>
            </p>
        </div>
    </div>
</dialog>

{include file='admin/footer.tpl'}

{include file='datatable.tpl'}

<script>
    tableConfig.serverSide = true;
    tableConfig.ajax = {
        url: '/admin/withdrawal/ajax',
        type: 'POST',
        dataSrc: 'withdrawals.data'
    };
    tableConfig.order = [
        [1, 'desc']
    ];
    tableConfig.columnDefs = [
        {
            targets: [0, 7],
            orderable: false
        }
    ];

    const table = $('#data-table').DataTable(tableConfig);
    const reloadTable = () => table.ajax.reload(null, false);

    function payWithdrawal(id) {
        confirmNotice('确定已经把钱打给用户？标记以后不能改。', () => request('POST', '/admin/withdrawal/' + id + '/pay', {}, reloadTable));
    }

    function rejectWithdrawal(id) {
        setValue('reason', '');
        document.getElementById('reject-dialog').showModal();
        document.getElementById('reject-button').onclick = () => request('POST', '/admin/withdrawal/' + id + '/reject', {
            reason: document.getElementById('reason').value
        }, reloadTable);
    }
</script>
