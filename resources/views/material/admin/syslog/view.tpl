{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">系统日志 #{$syslog->id}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <dl class="detail-list">
                            <dt>触发用户</dt>
                            <dd>{$syslog->user_id}</dd>
                            <dt>触发 IP</dt>
                            <dd>{$syslog->ip}</dd>
                            <dt>日志内容</dt>
                            <dd>{$syslog->message}</dd>
                            <dt>日志等级</dt>
                            <dd>{$syslog->level_text}</dd>
                            <dt>日志类别</dt>
                            <dd>{$syslog->channel_text}</dd>
                        </dl>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}
