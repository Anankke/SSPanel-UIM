{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">商品列表</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <a class="btn btn-brand" href="/admin/product/create"><span class="icon">add</span>&nbsp;创建</a>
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
        url: '/admin/product/ajax',
        type: 'POST',
        dataSrc: 'products'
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

    function deleteProduct(product_id) {
        confirmNotice('确定删除此产品？', () => request('DELETE', '/admin/product/' + product_id, {}, reloadTable));
    }

    function copyProduct(product_id) {
        confirmNotice('确定复制此产品？', () => request('POST', '/admin/product/' + product_id + '/copy', {}, reloadTable));
    }
</script>
