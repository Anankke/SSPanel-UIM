{include file='admin/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">系统状态</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">查看系统的运行状态</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-deck row-cards">
                <div class="col-sm-12 col-lg-12">
                    <div class="card">
                        <div class="card-body">
                            <table class="table table-transparent table-responsive">
                                <tr>
                                    <td>SSPanel-UIM 版本</td>
                                    <td class="text-end">
                                        <span id="version"><a href="#" id="version_check">{$version} </a></span>
                                        <div id="upgrade" class="mt-1" hidden>升级命令 <code class="user-select-all"></code></div>
                                    </td>
                                </tr>
                                <tr>
                                    <td>数据库版本</td>
                                    <td class="text-end">{$db_version}</td>
                                </tr>
                                {foreach $checks as $name => $check}
                                    <tr>
                                        <td>{$name}</td>
                                        <td class="text-end" data-status="{$check.status}">{$check.text} </td>
                                    </tr>
                                {/foreach}
                                <tr>
                                    <td>HTTPS 证书</td>
                                    <td class="text-end" id="certificate"></td>
                                </tr>
                                <tr>
                                    <td>订阅模板</td>
                                    <td class="text-end">
                                        {if $own_templates === []}
                                            全部用默认模板，随升级更新
                                        {else}
                                            {$own_templates|join:'、'} 是本站自己的，不随升级更新
                                            <a href="/admin/system/template">查看差别</a>
                                        {/if}
                                    </td>
                                </tr>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        const showBadge = function (cell, color, text) {
            $(cell).find('.badge').remove();
            const badge = document.createElement('span');
            badge.className = 'badge bg-' + color + ' text-' + color + '-fg';
            badge.textContent = text;
            cell.appendChild(badge);
        };

        const showStatus = function (cell, status) {
            const [color, text] = {
                ok: ['green', '正常'],
                warning: ['orange', '注意'],
                error: ['red', '异常']
            }[status];
            showBadge(cell, color, text);
        };

        const checkUpdate = function () {
            const cell = document.getElementById('version');
            const upgrade = document.getElementById('upgrade');

            $.ajax({
                url: '/admin/system/check_update',
                type: 'POST',
                dataType: "json",
                success: function (data) {
                    if (data.ret !== 1) {
                        showBadge(cell, 'orange', '检查失败：' + data.msg);
                    } else if (data.is_upto_date) {
                        showBadge(cell, 'green', '已是最新版本');
                    } else {
                        showBadge(cell, 'red', '有新版本 ' + data.latest_version + ' 可用');
                        upgrade.querySelector('code').textContent = data.command;
                        upgrade.hidden = data.command === '';
                    }
                },
                error: function () {
                    showBadge(cell, 'orange', '检查失败');
                }
            });
        };

        document.querySelectorAll('[data-status]').forEach(function (cell) {
            showStatus(cell, cell.dataset.status);
        });

        $('#version_check').click(function () {
            checkUpdate();
            return false;
        });
        checkUpdate();

        $.ajax({
            url: '/admin/system/check_certificate',
            type: 'POST',
            dataType: "json",
            success: function (data) {
                const cell = document.getElementById('certificate');
                cell.textContent = data.text + ' ';
                showStatus(cell, data.status);
            }
        });
    </script>

    {include file='admin/footer.tpl'}
