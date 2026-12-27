{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">审计规则</h1>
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

{include file='create_dialog.tpl' title='添加审计规则' details=['create_dialog' => $details['add_dialog']]}

{include file='admin/footer.tpl'}

{include file='datatable.tpl'}

<script>
    tableConfig.ajax = {
        url: '/admin/detect/ajax',
        type: 'POST',
        dataSrc: 'rules'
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
        request('POST', '/admin/detect/add', {
            {foreach $details['add_dialog'] as $field}
            {$field['id']}: document.getElementById('{$field['id']}').value,
            {/foreach}
        }, reloadTable);
    });

    function deleteRule(rule_id) {
        confirmNotice('确定删除此审计规则？', () => request('DELETE', '/admin/detect/' + rule_id, {}, reloadTable));
    }
</script>
