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
                    {include file='table.tpl'}
                </div>
            </div>
        </section>
    </div>
</main>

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
</script>
