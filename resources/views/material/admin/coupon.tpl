{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">优惠码</h1>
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

{$details['create_dialog'][] = ['id' => 'expire_time', 'info' => '过期时间（留空则为不限制）', 'type' => 'input']}
{include file='create_dialog.tpl' title='添加优惠码'}

{include file='admin/footer.tpl'}

{include file='datatable.tpl'}

<script>
    tableConfig.ajax = {
        url: '/admin/coupon/ajax',
        type: 'POST',
        dataSrc: 'coupons'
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

    document.getElementById('expire_time').type = 'datetime-local';
    setValue('expire_time', '');

    document.getElementById('create-button').addEventListener('click', function () {
        const data = {
            {foreach $details['create_dialog'] as $field}
            {$field['id']}: document.getElementById('{$field['id']}').value,
            {/foreach}
        };
        data.expire_time = data.expire_time && new Date(data.expire_time) / 1000;

        request('POST', '/admin/coupon', data, reloadTable);
    });

    function deleteCoupon(coupon_id) {
        confirmNotice('确定删除此优惠码？', () => request('DELETE', '/admin/coupon/' + coupon_id, {}, reloadTable));
    }

    function disableCoupon(coupon_id) {
        confirmNotice('确定禁用此优惠码？', () => request('POST', '/admin/coupon/' + coupon_id + '/disable', {}, reloadTable));
    }

    function enableCoupon(coupon_id) {
        confirmNotice('确定启用此优惠码？', () => request('POST', '/admin/coupon/' + coupon_id + '/enable', {}, reloadTable));
    }
</script>
