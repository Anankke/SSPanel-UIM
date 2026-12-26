{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">系统状态</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <dl class="detail-list">
                            <dt>SSPanel-UIM 版本</dt>
                            <dd>
                                <span id="version">{$version} </span>
                                <div id="upgrade" hidden>升级命令 <code></code></div>
                            </dd>
                            <dt>数据库版本</dt>
                            <dd>{$db_version}</dd>
                            {foreach $checks as $name => $check}
                                <dt>{$name}</dt>
                                <dd data-status="{$check.status}">{$check.text} </dd>
                            {/foreach}
                            <dt>HTTPS 证书</dt>
                            <dd id="certificate"></dd>
                            <dt>订阅模板</dt>
                            <dd>
                                {if $own_templates === []}
                                    全部用默认模板，随升级更新
                                {else}
                                    {$own_templates|join:'、'} 是本站自己的，不随升级更新
                                    <a href="/admin/system/template">查看差别</a>
                                {/if}
                            </dd>
                        </dl>
                        <button class="btn btn-brand" type="button" id="version_check"><span class="icon">refresh</span>&nbsp;检查更新</button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

<script>
    const statuses = {
        ok: ['green', '正常'],
        warning: ['orange', '注意'],
        error: ['red', '异常']
    };

    function showBadge(cell, [color, text]) {
        const badge = document.createElement('span');

        badge.className = 'card-tag tag-' + color;
        badge.textContent = text;
        cell.querySelector('.card-tag')?.remove();
        cell.append(badge);
    }

    async function check(url) {
        return (await fetch(url, { method: 'POST' })).json();
    }

    async function checkUpdate() {
        let status;

        try {
            const result = await check('/admin/system/check_update');

            if (result.ret !== 1) {
                status = ['orange', '检查失败：' + result.msg];
            } else if (result.is_upto_date) {
                status = ['green', '已是最新版本'];
            } else {
                status = ['red', '有新版本 ' + result.latest_version + ' 可用'];
                document.querySelector('#upgrade code').textContent = result.command;
                document.getElementById('upgrade').hidden = result.command === '';
            }
        } catch (error) {
            status = ['orange', '检查失败'];
        }

        showBadge(document.getElementById('version'), status);
    }

    async function checkCertificate() {
        const cell = document.getElementById('certificate');
        const result = await check('/admin/system/check_certificate');

        cell.textContent = result.text + ' ';
        showBadge(cell, statuses[result.status]);
    }

    document.querySelectorAll('[data-status]').forEach((cell) => showBadge(cell, statuses[cell.dataset.status]));
    document.getElementById('version_check').addEventListener('click', checkUpdate);
    checkUpdate();
    checkCertificate();
</script>
