<script src="/theme/material/js/jquery.min.js"></script>
<script src="/theme/material/js/jquery.dataTables.min.js"></script>
<script>
    let tableConfig = {
        autoWidth: false,
        pageLength: 10,
        dom: '<"data-table-bar"lf>r<"data-table-scroll"t><"data-table-bar"ip>',
        columns: [
            {foreach $details['field'] as $key => $value}
            {
                data: '{$key}'{if $key ne 'op'},
                render: $.fn.dataTable.render.text(){/if}{if in_array($key, $details['hidden']|default:[])},
                visible: false{/if}

            },
            {/foreach}
        ],
        language: {
            processing: '处理中...',
            lengthMenu: '显示 _MENU_ 条',
            zeroRecords: '没有匹配结果',
            info: '第 _START_ 至 _END_ 项结果，共 _TOTAL_ 项',
            infoEmpty: '第 0 至 0 项结果，共 0 项',
            infoFiltered: '(在 _MAX_ 项中查找)',
            search: '搜索',
            emptyTable: '表中数据为空',
            loadingRecords: '载入中...',
            paginate: {
                first: '首页',
                previous: '上页',
                next: '下页',
                last: '末页'
            },
            aria: {
                sortAscending: ': 以升序排列此列',
                sortDescending: ': 以降序排列此列'
            }
        }
    };
</script>
