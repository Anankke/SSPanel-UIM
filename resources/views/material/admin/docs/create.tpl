{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">创建文档</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <button class="btn btn-brand" type="button" data-toggle="modal"
                                data-target="#generate-docs"><span class="icon">auto_awesome</span>&nbsp;LLM 文档生成</button>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="title">文档标题</label>
                            <input class="form-control maxwidth-edit" id="title" type="text" value="">
                        </div>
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
                            </select>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="sort">排序</label>
                            <input class="form-control maxwidth-edit" id="sort" type="text" value="0">
                        </div>
                        <button class="btn btn-block btn-brand" type="button" id="create">保存</button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

<dialog class="modal-dialog modal-form" id="generate-docs">
    <div class="modal-content">
        <div class="modal-heading">
            <a class="modal-close" data-dismiss="modal">×</a>
            <h2 class="modal-title">使用 LLM 自动生成文档</h2>
        </div>
        <div class="modal-inner">
            <div class="form-group form-group-label">
                <label class="floating-label" for="question">文档生成提示</label>
                <input class="form-control maxwidth-edit" id="question" type="text">
            </div>
        </div>
        <div class="modal-footer">
            <p class="text-right">
                <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                <button class="btn btn-flat btn-brand-accent" data-dismiss="modal" id="generate" type="button">生成</button>
            </p>
        </div>
    </div>
</dialog>

{include file='admin/footer.tpl'}

{include file='tinymce.tpl'}

<script>
    document.getElementById('generate').addEventListener('click', function () {
        request('POST', '/admin/docs/generate', {
            question: document.getElementById('question').value
        }, (res) => tinyMCE.activeEditor.setContent(res.content));
    });

    document.getElementById('create').addEventListener('click', function () {
        request('POST', '/admin/docs', {
            {foreach $update_field as $key}
            {$key}: document.getElementById('{$key}').value,
            {/foreach}
            content: tinyMCE.activeEditor.getContent()
        }, () => setTimeout(() => location.href = document.referrer, {$config['jump_delay']}));
    });
</script>
