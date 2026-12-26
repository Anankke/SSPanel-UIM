{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">{$title}</h1>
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
    tableConfig.serverSide = {if $server_side}true{else}false{/if};
    tableConfig.ajax = {
        url: '{$url}',
        type: 'POST',
        dataSrc: '{$data_src}'
    };
    tableConfig.order = [
        [{$order|default:0}, 'desc']
    ];
    tableConfig.columnDefs = [
        {
            targets: [{$unsortable|join:', '}],
            orderable: false
        }
    ];

    $('#data-table').DataTable(tableConfig);
</script>
