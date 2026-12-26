{include file='admin/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">站点设置</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">密钥、地址和数据库连接在服务器的配置文件里改</span>
                    </div>
                </div>
                <div class="col-auto ms-auto d-print-none">
                    <div class="btn-list">
                        <a id="save-setting" href="#" class="btn btn-primary">
                            <i class="icon ti ti-device-floppy"></i>
                            保存
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="card">
                <div class="card-header">
                    <ul class="nav nav-tabs card-header-tabs" data-bs-toggle="tabs">
                        {foreach $tabs as $class => $tab}
                            <li class="nav-item">
                                <a href="#{$class}" class="nav-link{if $tab@first} active{/if}" data-bs-toggle="tab">{$tab}</a>
                            </li>
                        {/foreach}
                    </ul>
                </div>
                <form id="setting" class="card-body tab-content">
                    {foreach $tabs as $class => $tab}
                        <div class="tab-pane{if $tab@first} active show{/if}" id="{$class}">
                            {foreach $fields[$class] as $item => $field}
                                <div class="form-group mb-3 row">
                                    <label for="{$item}" class="form-label col-12 col-md-4 col-form-label">{$field.label}</label>
                                    <div class="col-12 col-md-8">
                                        {if $field.options !== []}
                                            <select id="{$item}" name="{$item}" class="form-select">
                                                {foreach $field.options as $value => $label}
                                                    <option value="{$value}"{if $value == $field.value} selected{/if}>{$label}</option>
                                                {/foreach}
                                            </select>
                                        {elseif $field.type === 'array'}
                                            <textarea id="{$item}" name="{$item}" class="form-control" rows="3">{$field.value}</textarea>
                                        {else}
                                            <input id="{$item}" name="{$item}" type="{if $field.type === 'int'}number{else}text{/if}" class="form-control" value="{$field.value}">
                                        {/if}
                                    </div>
                                </div>
                            {/foreach}
                        </div>
                    {/foreach}
                </form>
            </div>
        </div>
    </div>

    <script>
        $('#save-setting').click(function () {
            $.ajax({
                url: '/admin/setting/site',
                type: 'POST',
                dataType: 'json',
                data: $('#setting').serialize(),
                success: function (data) {
                    if (data.ret === 1) {
                        $('#success-message').text(data.msg);
                        successDialog.show();
                    } else {
                        $('#fail-message').text(data.msg);
                        failDialog.show();
                    }
                }
            });
            return false;
        });
    </script>

    {include file='admin/footer.tpl'}
