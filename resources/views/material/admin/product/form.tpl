{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">{$title}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">基础信息</p>
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="name">名称</label>
                            <input class="form-control maxwidth-edit" id="name" type="text"
                                   value="{$product->name|default:''}" required>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="price">价格</label>
                            <input class="form-control maxwidth-edit" id="price" type="text"
                                   value="{$product->price|default:''}" required>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="stock">库存（小于 0 时不限制）</label>
                            <input class="form-control maxwidth-edit" id="stock" type="text"
                                   value="{$product->stock|default:''}" required>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="display_order">次序（小的在前）</label>
                            <input class="form-control maxwidth-edit" id="display_order" type="number"
                                   value="{$product->display_order|default:0}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="status">销售状态</label>
                            <select class="form-control maxwidth-edit" id="status">
                                <option value="1">正常</option>
                                <option value="0"{if $method === 'PUT' && $product->status === 0} selected{/if}>下架</option>
                            </select>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="description">说明（显示在商店里，每行一条）</label>
                            <textarea class="form-control maxwidth-edit" id="description" rows="3">{if $method === 'PUT'}{$content->description}{/if}</textarea>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="type">类型</label>
                            <select class="form-control maxwidth-edit" id="type">
                                {foreach ['tabp' => '时间流量包', 'bandwidth' => '流量包', 'time' => '时间包'] as $type => $type_name}
                                    <option value="{$type}"{if $method === 'PUT' && $product->type === $type} selected{/if}>{$type_name}</option>
                                {/foreach}
                            </select>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">商品内容</p>
                        <div class="form-group form-group-label" id="time_option">
                            <label class="floating-label required" for="time">商品时长（天）</label>
                            <input class="form-control maxwidth-edit" id="time" type="text"
                                   value="{$content->time|default:''}">
                        </div>
                        <div class="form-group form-group-label" id="class_option">
                            <label class="floating-label required" for="class">等级</label>
                            <input class="form-control maxwidth-edit" id="class" type="text"
                                   value="{$content->class|default:''}">
                        </div>
                        <div class="form-group form-group-label" id="class_time_option">
                            <label class="floating-label required" for="class_time">等级时长（天）</label>
                            <input class="form-control maxwidth-edit" id="class_time" type="text"
                                   value="{$content->class_time|default:''}">
                        </div>
                        <div class="form-group form-group-label" id="bandwidth_option">
                            <label class="floating-label required" for="bandwidth">可用流量（GB）</label>
                            <input class="form-control maxwidth-edit" id="bandwidth" type="text"
                                   value="{$content->bandwidth|default:''}">
                        </div>
                        <div class="form-group form-group-label" id="reset_days_option">
                            <label class="floating-label" for="reset_days">流量重置周期（天，留空则不重置）</label>
                            <input class="form-control maxwidth-edit" id="reset_days" type="text"
                                   value="{if $method === 'PUT' && $content->reset_days > 0}{$content->reset_days}{/if}">
                        </div>
                        <div class="form-group form-group-label" id="reset_price_option">
                            <label class="floating-label" for="reset_price">重置流量的价格（元，留空则不卖）</label>
                            <input class="form-control maxwidth-edit" id="reset_price" type="text"
                                   value="{$content->reset_price|default:''}">
                            <p class="form-control-guide"><i class="material-icons">info</i>用这个套餐的人可以花这些钱把已用流量清零，到期时间和重置日不变。</p>
                        </div>
                        <div class="form-group form-group-label" id="periods_option">
                            <label class="floating-label" for="periods">其他周期</label>
                            <textarea class="form-control maxwidth-edit" id="periods" rows="3">{if $method === 'PUT'}{foreach $content->periods as $period}{$period->days} {$period->price}{if ! $period@last}{"\n"}{/if}{/foreach}{/if}</textarea>
                            <p class="form-control-guide"><i class="material-icons">info</i>每行写天数和价格，中间空一格，例如 90 55.00。同一个商品还可以按这些天数卖。商品时长和等级时长都换成这个天数，其余不变。</p>
                        </div>
                        <div class="form-group form-group-label" id="auto_renew_option">
                            <label class="floating-label" for="auto_renew">自动续费</label>
                            <select class="form-control maxwidth-edit" id="auto_renew">
                                <option value="1">可以</option>
                                <option value="0"{if $method === 'PUT' && ! $content->auto_renew} selected{/if}>不可以</option>
                            </select>
                            <p class="form-control-guide"><i class="material-icons">info</i>选「不可以」后，用户不能再打开自动续费；已经打开的，到期不扣款，只通知本人。</p>
                        </div>
                        <div class="form-group form-group-label" id="node_group_option">
                            <label class="floating-label" for="node_group">用户分组（留空则不改）</label>
                            <input class="form-control maxwidth-edit" id="node_group" type="text"
                                   value="{$content->node_group|default:''}">
                        </div>
                        <div class="form-group form-group-label" id="speed_limit_option">
                            <label class="floating-label required" for="speed_limit">速率限制（Mbps）</label>
                            <input class="form-control maxwidth-edit" id="speed_limit" type="text"
                                   value="{$content->speed_limit|default:''}">
                        </div>
                        <div class="form-group form-group-label" id="ip_limit_option">
                            <label class="floating-label required" for="ip_limit">同时连接 IP 限制</label>
                            <input class="form-control maxwidth-edit" id="ip_limit" type="text"
                                   value="{$content->ip_limit|default:''}">
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">购买限制</p>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="class_required">用户等级要求</label>
                            <input class="form-control maxwidth-edit" id="class_required" type="text"
                                   value="{$limit->class_required|default:''}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="node_group_required">用户所在的节点组</label>
                            <input class="form-control maxwidth-edit" id="node_group_required" type="text"
                                   value="{$limit->node_group_required|default:''}">
                        </div>
                        <div class="form-group form-group-label">
                            <div class="checkbox switch">
                                <label for="new_user_required">
                                    <input class="access-hide" id="new_user_required" type="checkbox"{if $method === 'PUT' && $limit->new_user_required === 1} checked{/if}><span class="switch-toggle"></span>仅限新用户购买
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <button class="btn btn-block btn-brand" id="{$button_id}" type="button">保存</button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

<script>
    const contentFields = {
        tabp: ['time', 'class', 'class_time', 'bandwidth', 'reset_days', 'reset_price', 'periods', 'auto_renew', 'node_group', 'speed_limit', 'ip_limit'],
        time: ['time', 'class', 'class_time', 'periods', 'node_group', 'speed_limit', 'ip_limit'],
        bandwidth: ['bandwidth']
    };
    const optionalFields = ['reset_days', 'reset_price', 'periods', 'auto_renew', 'node_group'];

    function showContentFields() {
        const used = contentFields[document.getElementById('type').value];

        contentFields.tabp.forEach((field) => {
            document.getElementById(field + '_option').hidden = !used.includes(field);
            document.getElementById(field).required = used.includes(field) && !optionalFields.includes(field);
        });
    }

    document.getElementById('type').addEventListener('change', showContentFields);
    showContentFields();

    document.getElementById('{$button_id}').addEventListener('click', function () {
        if (document.querySelector('input[required]:invalid')) {
            showResult(false, '请填写所有必要栏位');
            return;
        }

        const data = {
            {foreach $update_field as $key}
            {$key}: document.getElementById('{$key}').value,
            {/foreach}
            new_user_required: document.getElementById('new_user_required').checked
        };
        {if $method === 'PUT'}

        // 没改过的库存不提交，页面打开以后卖掉的才不会被写回去
        if (data.stock === document.getElementById('stock').defaultValue) {
            delete data.stock;
        }
        {/if}

        request('{$method}', '{$url}', data, () => setTimeout(() => location.href = document.referrer, {$config['jump_delay']}));
    });
</script>
