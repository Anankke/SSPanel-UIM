{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">创建公告</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <textarea id="tinymce"></textarea>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="status">状态</label>
                            <select class="form-control maxwidth-edit" id="status">
                                <option value="0">未发布</option>
                                <option value="1">已发布</option>
                                <option value="2">置顶</option>
                            </select>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="sort">排序</label>
                            <input class="form-control maxwidth-edit" id="sort" type="text" value="0">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="email_notify_class">邮件通知的用户等级</label>
                            <input class="form-control maxwidth-edit" id="email_notify_class" type="text" value="0">
                        </div>
                        <div class="form-group">
                            <div class="checkbox switch">
                                <label for="email_notify">
                                    <input class="access-hide" id="email_notify" type="checkbox"><span class="switch-toggle"></span>发送邮件通知
                                </label>
                            </div>
                        </div>
                        <button class="btn btn-block btn-brand" type="button" id="create">保存</button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

{include file='tinymce.tpl'}

<script>
    document.getElementById('create').addEventListener('click', function () {
        request('POST', '/admin/announcement', {
            {foreach $update_field as $key}
            {$key}: document.getElementById('{$key}').value,
            {/foreach}
            email_notify_class: document.getElementById('email_notify_class').value,
            email_notify: document.getElementById('email_notify').checked,
            content: tinyMCE.activeEditor.getContent()
        }, () => setTimeout(() => location.href = document.referrer, {$config['jump_delay']}));
    });
</script>
