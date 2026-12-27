{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">审计记录</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <div class="table-responsive table-user">
                            <table class="table table-hover">
                                <tr>
                                    <th>事件 ID</th>
                                    <th>节点 ID</th>
                                    <th>节点名称</th>
                                    <th>规则 ID</th>
                                    <th>名称</th>
                                    <th>描述</th>
                                    <th>正则表达式</th>
                                    <th>类型</th>
                                    <th>时间</th>
                                </tr>
                                {foreach $logs as $log}
                                    <tr>
                                        <td>#{$log->id}</td>
                                        <td>{$log->node_id}</td>
                                        <td>{$log->node_name}</td>
                                        <td>{$log->list_id}</td>
                                        <td>{$log->rule->name}</td>
                                        <td>{$log->rule->text}</td>
                                        <td>{$log->rule->regex}</td>
                                        <td>{$log->rule->type}</td>
                                        <td>{$log->datetime}</td>
                                    </tr>
                                {foreachelse}
                                    <tr>
                                        <td colspan="9">暂无审计记录</td>
                                    </tr>
                                {/foreach}
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
