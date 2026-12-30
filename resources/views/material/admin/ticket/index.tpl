{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">工单列表</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <button class="btn btn-brand" type="button" data-toggle="modal"
                                data-target="#open-ticket"><span class="icon">add</span>&nbsp;开工单</button>
                    </div>
                    {include file='table.tpl'}
                </div>
            </div>
        </section>
    </div>
</main>

<dialog class="modal-dialog modal-form" id="open-ticket">
    <div class="modal-content">
        <div class="modal-heading">
            <a class="modal-close" data-dismiss="modal">×</a>
            <h2 class="modal-title">开工单</h2>
        </div>
        <div class="modal-inner">
            <div class="form-group form-group-label">
                <label class="floating-label" for="ticket-user">用户编号或邮箱</label>
                <input class="form-control maxwidth-edit" id="ticket-user" type="text" value="{$ticket_user}" autocomplete="off">
            </div>
            <div class="form-group form-group-label">
                <label class="floating-label" for="ticket-type">类型</label>
                <select class="form-control maxwidth-edit" id="ticket-type" autocomplete="off">
                    {foreach $types as $type => $name}
                        <option value="{$type}"{if $type === 'other'} selected{/if}>{$name}</option>
                    {/foreach}
                </select>
            </div>
            <div class="form-group form-group-label">
                <label class="floating-label" for="ticket-title">主题</label>
                <input class="form-control maxwidth-edit" id="ticket-title" type="text" maxlength="255" autocomplete="off">
            </div>
            <div class="form-group form-group-label">
                <label class="floating-label" for="ticket-comment">内容</label>
                <textarea class="form-control maxwidth-edit" id="ticket-comment" rows="8"></textarea>
            </div>
            <div class="form-group form-group-label">
                <label class="floating-label" for="ticket-notice">通知</label>
                <select class="form-control maxwidth-edit" id="ticket-notice" autocomplete="off">
                    <option value="link" selected>只通知，请他登录查看</option>
                    <option value="content">通知里带上内容</option>
                </select>
            </div>
        </div>
        <div class="modal-footer">
            <p class="text-right">
                <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                <button class="btn btn-flat btn-brand-accent" data-dismiss="modal" type="button"
                        hx-post="/admin/ticket/open" hx-swap="none" hx-disabled-elt="this"
                        hx-vals='js:{
                            user: document.getElementById("ticket-user").value,
                            type: document.getElementById("ticket-type").value,
                            title: document.getElementById("ticket-title").value,
                            comment: document.getElementById("ticket-comment").value,
                            notice: document.getElementById("ticket-notice").value,
                        }'>开工单</button>
            </p>
        </div>
    </div>
</dialog>

{include file='admin/footer.tpl'}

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

    const table = $('#data-table').DataTable(tableConfig);
    const reloadTable = () => table.ajax.reload(null, false);

    function closeTicket(ticket_id) {
        confirmNotice('确定关闭此工单？', () => request('POST', '/admin/ticket/' + ticket_id + '/close', {}, reloadTable));
    }

    function deleteTicket(ticket_id) {
        confirmNotice('确定删除此工单？', () => request('DELETE', '/admin/ticket/' + ticket_id, {}, reloadTable));
    }
    {if $ticket_user !== ''}

    document.getElementById('open-ticket').showModal();
    {/if}
</script>
