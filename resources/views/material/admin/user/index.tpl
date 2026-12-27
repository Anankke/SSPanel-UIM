{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">用户列表</h1>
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

{include file='create_dialog.tpl' title='添加用户'}

{include file='admin/footer.tpl'}

{include file='datatable.tpl'}

<script>
    tableConfig.serverSide = true;
    tableConfig.ajax = {
        url: '/admin/user/ajax',
        type: 'POST',
        dataSrc: 'users.data'
    };
    tableConfig.order = [
        [1, 'asc']
    ];
    tableConfig.columnDefs = [
        {
            targets: [0, 6, 7],
            orderable: false
        }
    ];

    const table = $('#data-table').DataTable(tableConfig);
    const reloadTable = () => table.ajax.reload(null, false);

    $('#create-button').on('click', function () {
        request('POST', '/admin/user/create', {
            {foreach $details['create_dialog'] as $field}
            {$field['id']}: $('#{$field['id']}').val(),
            {/foreach}
        }, reloadTable);
    });

    function deleteUser(user_id) {
        confirmNotice('确定删除此用户？', () => request('DELETE', '/admin/user/' + user_id, {}, reloadTable));
    }
</script>
