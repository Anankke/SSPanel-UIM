{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">账单列表</h1>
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
        url: '/admin/invoice/ajax',
        type: 'POST',
        dataSrc: 'invoices.data'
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

    $('#data-table').DataTable(tableConfig);
</script>
