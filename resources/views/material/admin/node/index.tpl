{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">节点列表</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <a class="btn btn-brand" href="/admin/node/create"><span class="icon">add</span>&nbsp;创建</a>
                    </div>
                    {include file='table.tpl'}
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

{include file='datatable.tpl'}

<script>
    tableConfig.ajax = {
        url: '/admin/node/ajax',
        type: 'POST',
        dataSrc: 'nodes'
    };
    tableConfig.order = [
        [1, 'asc']
    ];
    tableConfig.columnDefs = [
        {
            targets: [0],
            orderable: false
        }
    ];

    const table = $('#data-table').DataTable(tableConfig);
    const reloadTable = () => table.ajax.reload(null, false);

    function deleteNode(node_id) {
        confirmNotice('确定删除此节点？', () => request('DELETE', '/admin/node/' + node_id, {}, reloadTable));
    }

    function copyNode(node_id) {
        confirmNotice('确定复制此节点？', () => request('POST', '/admin/node/' + node_id + '/copy', {}, reloadTable));
    }
</script>
