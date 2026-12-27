{include file='admin/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">商品 #{$product->id}</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">编辑商品信息</span>
                    </div>
                </div>
                <div class="col-auto ms-auto d-print-none">
                    <div class="btn-list">
                        <a id="save-product" href="#" class="btn btn-primary">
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
            <div class="row row-deck row-cards">
                <div class="col-md-6 col-sm-12">
                    <div class="card">
                        <div class="card-header card-header-light">
                            <h3 class="card-title">基础信息</h3>
                        </div>
                        <div class="card-body">
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label required">名称</label>
                                <div class="col">
                                    <input id="name" type="text" class="form-control"
                                           value="{$product->name}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label required">价格</label>
                                <div class="col">
                                    <input id="price" type="text" class="form-control"
                                           value="{$product->price}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label required">库存（小于0时不限制）</label>
                                <div class="col">
                                    <input id="stock" type="text" class="form-control"
                                           value="{$product->stock}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">次序（小的在前）</label>
                                <div class="col">
                                    <input id="display_order" type="number" class="form-control" value="{$product->display_order}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">销售状态</label>
                                <div class="col">
                                    <select id="status" class="col form-select">
                                        <option value="1" {if $product->status === 1}selected{/if}>正常</option>
                                        <option value="0" {if $product->status === 0}selected{/if}>下架</option>
                                    </select>
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">说明</label>
                                <div class="col">
                                    <textarea id="description" class="form-control" rows="3">{$content->description}</textarea>
                                    <small class="form-hint">显示在商店里，每行一条</small>
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">类型</label>
                                <div class="col">
                                    <select id="type" class="col form-select">
                                        <option value="tabp" {if $product->type === "tabp"}selected{/if}>时间流量包
                                        </option>
                                        <option value="time" {if $product->type === "time"}selected{/if}>时间包</option>
                                        <option value="bandwidth" {if $product->type === "bandwidth"}selected{/if}>
                                            流量包
                                        </option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-sm-12">
                    <div class="card">
                        <div class="card-header card-header-light">
                            <h3 class="card-title">商品内容</h3>
                        </div>
                        <div class="card-body">
                            <div id="time_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label required">商品时长 (天)</label>
                                <div class="col">
                                    <input id="time" type="text" class="form-control"
                                           value="{$content->time}">
                                </div>
                            </div>
                            <div id="class_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label required">等级</label>
                                <div class="col">
                                    <input id="class" type="text" class="form-control"
                                           value="{$content->class}">
                                </div>
                            </div>
                            <div id="class_time_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label required">等级时长 (天)</label>
                                <div class="col">
                                    <input id="class_time" type="text" class="form-control"
                                           value="{$content->class_time}">
                                </div>
                            </div>
                            <div id="bandwidth_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label required">可用流量 (GB)</label>
                                <div class="col">
                                    <input id="bandwidth" type="text" class="form-control"
                                           value="{$content->bandwidth}">
                                </div>
                            </div>
                            <div id="reset_days_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">流量重置周期 (天，留空则不重置)</label>
                                <div class="col">
                                    <input id="reset_days" type="text" class="form-control"
                                           value="{if $content->reset_days > 0}{$content->reset_days}{/if}">
                                </div>
                            </div>
                            <div id="reset_price_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">重置流量的价格 (元，留空则不卖)</label>
                                <div class="col">
                                    <input id="reset_price" type="text" class="form-control"
                                           value="{$content->reset_price}">
                                    <small class="form-hint">用这个套餐的人可以花这些钱把已用流量清零，到期时间和重置日不变。</small>
                                </div>
                            </div>
                            <div id="periods_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">其他周期</label>
                                <div class="col">
                                    <textarea id="periods" class="form-control" rows="3" placeholder="90 55.00">{foreach $content->periods as $period}{$period->days} {$period->price}{if ! $period@last}{"\n"}{/if}{/foreach}</textarea>
                                    <small class="form-hint">同一个商品还可以按这些天数卖，每行写天数和价格，中间空一格。商品时长和等级时长都换成这个天数，其余不变。</small>
                                </div>
                            </div>
                            <div id="auto_renew_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">自动续费</label>
                                <div class="col">
                                    <select id="auto_renew" class="col form-select">
                                        <option value="1">可以</option>
                                        <option value="0"{if ! $content->auto_renew} selected{/if}>不可以</option>
                                    </select>
                                    <small class="form-hint">选「不可以」后，用户不能再打开自动续费；已经打开的，到期不扣款，只通知本人。</small>
                                </div>
                            </div>
                            <div id="node_group_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">用户分组（留空则不改）</label>
                                <div class="col">
                                    <input id="node_group" type="text" class="form-control"
                                           value="{$content->node_group}">
                                </div>
                            </div>
                            <div id="speed_limit_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label required">速率限制 (Mbps)</label>
                                <div class="col">
                                    <input id="speed_limit" type="text" class="form-control"
                                           value="{$content->speed_limit}">
                                </div>
                            </div>
                            <div id="ip_limit_option" class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label required">同时连接IP限制</label>
                                <div class="col">
                                    <input id="ip_limit" type="text" class="form-control"
                                           value="{$content->ip_limit}">
                                </div>
                            </div>
                            <div class="hr-text">
                                <span>购买限制</span>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">用户等级要求</label>
                                <div class="col">
                                    <input id="class_required" type="text" class="form-control"
                                           value="{$limit->class_required}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">用户所在的节点组</label>
                                <div class="col">
                                    <input id="node_group_required" type="text" class="form-control"
                                           value="{$limit->node_group_required}">
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="row">
                                    <span class="col">仅限新用户购买</span>
                                    <span class="col-auto">
                                        <label class="form-check form-check-single form-switch">
                                            <input id="new_user_required" class="form-check-input" type="checkbox"
                                                   {if $limit->new_user_required === 1}checked="" {/if}>
                                        </label>
                                    </span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    $(function () {
        $("#type").change();
    });

    $("#type").on("change", function () {
        if (this.value === "bandwidth") {
            $("#time_option").hide();
            $("#class_option").hide();
            $("#class_time_option").hide();
            $("#bandwidth_option").show();
            $("#reset_days_option").hide();
            $("#reset_price_option").hide();
            $("#periods_option").hide();
            $("#auto_renew_option").hide();
            $("#node_group_option").hide();
            $("#speed_limit_option").hide();
            $("#ip_limit_option").hide();
            $("#time").prop("required", false);
            $("#class").prop("required", false);
            $("#class_time").prop("required", false);
            $("#bandwidth").prop("required", true);
            $("#speed_limit").prop("required", false);
            $("#ip_limit").prop("required", false);
        } else if (this.value === "time") {
            $("#time_option").show();
            $("#class_option").show();
            $("#class_time_option").show();
            $("#bandwidth_option").hide();
            $("#reset_days_option").hide();
            $("#reset_price_option").hide();
            $("#periods_option").show();
            $("#auto_renew_option").hide();
            $("#node_group_option").show();
            $("#speed_limit_option").show();
            $("#ip_limit_option").show();
            $("#time").prop("required", true);
            $("#class").prop("required", true);
            $("#class_time").prop("required", true);
            $("#bandwidth").prop("required", false);
            $("#speed_limit").prop("required", true);
            $("#ip_limit").prop("required", true);
        } else {
            $("#time_option").show();
            $("#class_option").show();
            $("#class_time_option").show();
            $("#bandwidth_option").show();
            $("#reset_days_option").show();
            $("#reset_price_option").show();
            $("#periods_option").show();
            $("#auto_renew_option").show();
            $("#node_group_option").show();
            $("#speed_limit_option").show();
            $("#ip_limit_option").show();
            $("#time").prop("required", true);
            $("#class").prop("required", true);
            $("#class_time").prop("required", true);
            $("#bandwidth").prop("required", true);
            $("#speed_limit").prop("required", true);
            $("#ip_limit").prop("required", true);
        }
    });

    $("#save-product").click(function () {
        let emptyFields = $('input[required]').filter(function () {
            return $(this).val() === '';
        });

        if (emptyFields.length > 0) {
            $("#fail-message").text("请填写所有必要栏位");
            failDialog.show();
        } else {
            const data = {
                {foreach $update_field as $key}
                {$key}: $('#{$key}').val(),
                {/foreach}
                new_user_required: $("#new_user_required").is(":checked"),
            };

            // 没改过的库存不提交，页面打开以后卖掉的才不会被写回去
            if (data.stock === $("#stock").prop("defaultValue")) {
                delete data.stock;
            }

            $.ajax({
                url: '/admin/product/{$product->id}',
                type: 'PUT',
                dataType: "json",
                data: data,
                success: function (data) {
                    if (data.ret === 1) {
                        $('#success-message').text(data.msg);
                        successDialog.show();
                        window.setTimeout("location.href=top.document.referrer", {$config['jump_delay']});
                    } else {
                        $('#fail-message').text(data.msg);
                        failDialog.show();
                    }
                }
            })
        }
    });
</script>

{include file='admin/footer.tpl'}
