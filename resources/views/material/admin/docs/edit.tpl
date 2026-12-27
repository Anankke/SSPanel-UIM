{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">编辑文档 #{$doc->id}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="title">文档标题</label>
                            <input class="form-control maxwidth-edit" id="title" type="text" value="{$doc->title}">
                        </div>
                        <textarea id="tinymce">{$doc->content}</textarea>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="status">状态</label>
                            <select class="form-control maxwidth-edit" id="status">
                                <option value="0"{if $doc->status == 0} selected{/if}>未发布</option>
                                <option value="1"{if $doc->status == 1} selected{/if}>已发布</option>
                            </select>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="sort">排序</label>
                            <input class="form-control maxwidth-edit" id="sort" type="text" value="{$doc->sort}">
                        </div>
                        <button class="btn btn-block btn-brand" type="button" id="save">保存</button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

{include file='tinymce.tpl'}

<script>
    document.getElementById('save').addEventListener('click', function () {
        request('PUT', '/admin/docs/{$doc->id}', {
            {foreach $update_field as $key}
            {$key}: document.getElementById('{$key}').value,
            {/foreach}
            content: tinyMCE.activeEditor.getContent()
        }, () => setTimeout(() => location.href = document.referrer, {$config['jump_delay']}));
    });
</script>
