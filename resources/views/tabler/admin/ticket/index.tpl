{include file='admin/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">工单列表</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">查看并回复用户工单</span>
                    </div>
                </div>
                <div class="col-auto">
                    <div class="btn-list">
                        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#open-ticket">
                            <i class="icon ti ti-plus"></i>
                            开工单
                        </button>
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

    <div class="modal modal-blur fade" id="open-ticket" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">开工单</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="ticket-user">用户</label>
                        <input id="ticket-user" type="text" class="form-control" value="{$ticket_user}"
                               placeholder="编号或邮箱" autocomplete="off">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ticket-type">类型</label>
                        <select id="ticket-type" class="form-select" autocomplete="off">
                            {foreach $types as $type => $name}
                                <option value="{$type}"{if $type === 'other'} selected{/if}>{$name}</option>
                            {/foreach}
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ticket-title">主题</label>
                        <input id="ticket-title" type="text" class="form-control" maxlength="255" autocomplete="off">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ticket-comment">内容</label>
                        <textarea id="ticket-comment" class="form-control" rows="10"></textarea>
                    </div>
                    <div>
                        <label class="form-label" for="ticket-notice">通知</label>
                        <select id="ticket-notice" class="form-select" autocomplete="off">
                            <option value="link" selected>只通知，请他登录查看</option>
                            <option value="content">通知里带上内容</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn me-auto" data-bs-dismiss="modal">取消</button>
                    <button class="btn btn-primary" data-bs-dismiss="modal"
                            hx-post="/admin/ticket/open" hx-swap="none" hx-disabled-elt="this"
                            hx-vals='js:{
                                user: document.getElementById("ticket-user").value,
                                type: document.getElementById("ticket-type").value,
                                title: document.getElementById("ticket-title").value,
                                comment: document.getElementById("ticket-comment").value,
                                notice: document.getElementById("ticket-notice").value,
                            }'>
                        开工单
                    </button>
                </div>
            </div>
        </div>
    </div>

    {include file='datatable.tpl'}

    <script>
        tableConfig.serverSide = true;
        tableConfig.ajax = {
            url: '/admin/ticket/ajax',
            type: 'POST',
            dataSrc: 'tickets.data'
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

        let table = new DataTable('#data-table', tableConfig);

        function loadTable() {
            table;
        }

        function closeTicket(ticket_id) {
            $('#notice-message').text('确定关闭此工单？');
            noticeDialog.show();
            $('#notice-confirm').off('click').on('click', function () {
                $.ajax({
                    url: "/admin/ticket/" + ticket_id + '/close',
                    type: 'POST',
                    dataType: "json",
                    success: function (data) {
                        if (data.ret === 1) {
                            $('#success-message').text(data.msg);
                            successDialog.show();
                            reloadTableAjax();
                        } else {
                            $('#fail-message').text(data.msg);
                            failDialog.show();
                        }
                    }
                });
            });
        }

        function deleteTicket(ticket_id) {
            $('#notice-message').text('确定删除此工单？');
            noticeDialog.show();
            $('#notice-confirm').off('click').on('click', function () {
                $.ajax({
                    url: "/admin/ticket/" + ticket_id,
                    type: 'DELETE',
                    dataType: "json",
                    success: function (data) {
                        if (data.ret === 1) {
                            $('#success-message').text(data.msg);
                            successDialog.show();
                            reloadTableAjax();
                        } else {
                            $('#fail-message').text(data.msg);
                            failDialog.show();
                        }
                    }
                })
            });
        }

        function reloadTableAjax() {
            table.ajax.reload(null, false);
        }

        loadTable();
        {if $ticket_user !== ''}

        window.addEventListener('load', () => tabler.bootstrap.Modal.getOrCreateInstance('#open-ticket').show());
        {/if}
    </script>

{include file='admin/footer.tpl'}
