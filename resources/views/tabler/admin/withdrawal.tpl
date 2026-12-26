{include file='admin/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">提现申请</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">
                            先自己打款，再在这里标记
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-deck row-cards">
                <div class="col-12">
                    <div class="card">
                        <div class="table-responsive">
                            <table id="data-table" class="table card-table table-vcenter text-nowrap datatable">
                                <thead>
                                <tr>
                                    {foreach $details['field'] as $key => $value}
                                        <th>{$value}</th>
                                    {/foreach}
                                </tr>
                                </thead>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal modal-blur fade" id="reject-dialog" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">退回提现申请</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>钱会退回用户的佣金，原因用户看得到。</p>
                    <textarea id="reason" class="form-control" rows="3" aria-label="退回的原因" placeholder="退回的原因"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn me-auto" data-bs-dismiss="modal">取消</button>
                    <button type="button" class="btn btn-red" data-bs-dismiss="modal" id="reject-button">退回</button>
                </div>
            </div>
        </div>
    </div>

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

        const table = new DataTable('#data-table', tableConfig);
        const reloadTable = () => table.ajax.reload(null, false);

        function payWithdrawal(id) {
            $('#notice-message').text('确定已经把钱打给用户？标记以后不能改。');
            noticeDialog.show();
            $('#notice-confirm').off('click').on('click', function () {
                request('POST', '/admin/withdrawal/' + id + '/pay', {}, reloadTable);
            });
        }

        function rejectWithdrawal(id) {
            $('#reason').val('');
            tabler.bootstrap.Modal.getOrCreateInstance('#reject-dialog').show();
            $('#reject-button').off('click').on('click', function () {
                request('POST', '/admin/withdrawal/' + id + '/reject', { reason: $('#reason').val() }, reloadTable);
            });
        }
    </script>

    {include file='admin/footer.tpl'}
