{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">礼品卡</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <button class="btn btn-brand" type="button" data-toggle="modal"
                                data-target="#create-dialog"><span class="icon">add</span>&nbsp;创建</button>
                    </div>
                    {include file='table.tpl'}
                </div>
            </div>
        </section>
    </div>
</main>

{include file='create_dialog.tpl' title='添加礼品卡'}

{include file='admin/footer.tpl'}

{include file='datatable.tpl'}

<script>
    tableConfig.serverSide = true;
    tableConfig.ajax = {
        url: '/admin/giftcard/ajax',
        type: 'POST',
        dataSrc: 'giftcards.data'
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

    document.getElementById('create-button').addEventListener('click', function () {
        request('POST', '/admin/giftcard', {
            {foreach $details['create_dialog'] as $field}
            {$field['id']}: document.getElementById('{$field['id']}').value,
            {/foreach}
        }, reloadTable);
    });

    function deleteGiftCard(giftcard_id) {
        confirmNotice('确定删除此礼品卡？', () => request('DELETE', '/admin/giftcard/' + giftcard_id, {}, reloadTable));
    }
</script>
