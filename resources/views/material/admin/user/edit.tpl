{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">用户编辑 #{$edit_user->id}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <a class="btn btn-brand" href="/admin/ticket?user={$edit_user->id}"><span class="icon">add</span>&nbsp;开工单</a>
                        <p class="card-heading">账户信息</p>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="email">邮箱</label>
                            <input class="form-control maxwidth-edit" id="email" type="email"
                                   value="{$edit_user->email}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="user_name">用户名</label>
                            <input class="form-control maxwidth-edit" id="user_name" type="text"
                                   value="{$edit_user->user_name}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="pass">账户密码（不修改请留空）</label>
                            <input class="form-control maxwidth-edit" id="pass" type="text" autocomplete="off">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="money">账户余额</label>
                            <input class="form-control maxwidth-edit" id="money" type="text"
                                   value="{$edit_user->money}" readonly>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="money_adjust">余额调整（正数增加，负数扣除）</label>
                            <input class="form-control maxwidth-edit" id="money_adjust" type="number" step="0.01">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="money_remark">调整备注（留空则写默认备注）</label>
                            <input class="form-control maxwidth-edit" id="money_remark" type="text">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="commission">佣金</label>
                            <input class="form-control maxwidth-edit" id="commission" type="text"
                                   value="{$edit_user->commission}" readonly>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="commission_adjust">佣金调整（正数增加，负数扣除）</label>
                            <input class="form-control maxwidth-edit" id="commission_adjust" type="number" step="0.01">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="commission_remark">佣金调整备注（留空则写默认备注）</label>
                            <input class="form-control maxwidth-edit" id="commission_remark" type="text">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="ref_by">邀请人</label>
                            <input class="form-control maxwidth-edit" id="ref_by" type="text"
                                   value="{$edit_user->ref_by}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="discount">个人折扣（%，10 就是减 10%，和优惠码都按原价算，充值不减）</label>
                            <input class="form-control maxwidth-edit" id="discount" type="text"
                                   value="{$edit_user->discount}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="commission_rate">返利比例（%，0 跟随站点；站点的返利模式选了不返利，这里也不返）</label>
                            <input class="form-control maxwidth-edit" id="commission_rate" type="text"
                                   value="{$edit_user->commission_rate}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="commission_type">返几次</label>
                            <select class="form-control maxwidth-edit" id="commission_type">
                                <option value="0"{if $edit_user->commission_type === 0} selected{/if}>跟随站点</option>
                                <option value="1"{if $edit_user->commission_type === 1} selected{/if}>每单都返</option>
                                <option value="2"{if $edit_user->commission_type === 2} selected{/if}>只返首单</option>
                            </select>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="port">SS 端口</label>
                            <input class="form-control maxwidth-edit" id="port" type="text"
                                   value="{$edit_user->port}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="method">SS 加密方式</label>
                            <select class="form-control maxwidth-edit" id="method">
                                {foreach $ss_methods as $method}
                                    <option value="{$method}"{if $edit_user->method === $method} selected{/if}>{$method}</option>
                                {/foreach}
                            </select>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="reg_ip">注册 IP</label>
                            <input class="form-control maxwidth-edit" id="reg_ip" type="text"
                                   value="{$edit_user->reg_ip}" readonly>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="reg_date">注册日期</label>
                            <input class="form-control maxwidth-edit" id="reg_date" type="text"
                                   value="{$edit_user->reg_date}" readonly>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="last_use_time">最后使用时间</label>
                            <input class="form-control maxwidth-edit" id="last_use_time" type="text"
                                   value="{$edit_user->last_use_time}" readonly>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="last_check_in_time">最后签到时间</label>
                            <input class="form-control maxwidth-edit" id="last_check_in_time" type="text"
                                   value="{$edit_user->last_check_in_time}" readonly>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="last_login_time">最后登录时间</label>
                            <input class="form-control maxwidth-edit" id="last_login_time" type="text"
                                   value="{$edit_user->last_login_time}" readonly>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">使用限制</p>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="transfer_enable">流量限制</label>
                            <input class="form-control maxwidth-edit" id="transfer_enable" type="text"
                                   value="{$edit_user->enableTraffic()}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="used_traffic">当期用量</label>
                            <input class="form-control maxwidth-edit" id="used_traffic" type="text"
                                   value="{$edit_user->usedTraffic()}" readonly>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="total_traffic">累计用量</label>
                            <input class="form-control maxwidth-edit" id="total_traffic" type="text"
                                   value="{$edit_user->totalTraffic()}" readonly>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="node_group">节点群组</label>
                            <input class="form-control maxwidth-edit" id="node_group" type="text"
                                   value="{$edit_user->node_group}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="class">账户等级</label>
                            <input class="form-control maxwidth-edit" id="class" type="text"
                                   value="{$edit_user->class}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="class_expire">等级过期时间</label>
                            <input class="form-control maxwidth-edit" id="class_expire" type="text"
                                   value="{$edit_user->class_expire}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="auto_reset_day">免费用户流量重置日</label>
                            <input class="form-control maxwidth-edit" id="auto_reset_day" type="text"
                                   value="{$edit_user->auto_reset_day}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="auto_reset_bandwidth">重置的免费流量（GB）</label>
                            <input class="form-control maxwidth-edit" id="auto_reset_bandwidth" type="text"
                                   value="{$edit_user->auto_reset_bandwidth}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="node_speedlimit">速度限制（Mbps）</label>
                            <input class="form-control maxwidth-edit" id="node_speedlimit" type="text"
                                   value="{$edit_user->node_speedlimit}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="node_iplimit">同时连接 IP 限制</label>
                            <input class="form-control maxwidth-edit" id="node_iplimit" type="text"
                                   value="{$edit_user->node_iplimit}">
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">其他设置</p>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="locale">显示语言</label>
                            <select class="form-control maxwidth-edit" id="locale">
                                {foreach $locales as $locale}
                                    <option value="{$locale}"{if $edit_user->locale === $locale} selected{/if}>{$locale}</option>
                                {/foreach}
                            </select>
                        </div>
                        <div class="form-group form-group-label">
                            <div class="checkbox switch">
                                <label for="is_admin">
                                    <input class="access-hide" id="is_admin" type="checkbox"{if $edit_user->is_admin} checked{/if}><span class="switch-toggle"></span>管理员
                                </label>
                            </div>
                        </div>
                        {if $mfa_enabled}
                            <div class="form-group" id="mfa">
                                <button class="btn btn-red" type="button"
                                        hx-delete="/admin/user/{$edit_user->id}/mfa" hx-target="#mfa" hx-swap="delete" hx-disabled-elt="this"
                                        hx-confirm="确认清掉此用户的全部验证方式，含通行密钥？清掉后只用密码就能登录。">清掉全部验证方式</button>
                            </div>
                        {/if}
                        <div class="form-group form-group-label">
                            <div class="checkbox switch">
                                <label for="is_shadow_banned">
                                    <input class="access-hide" id="is_shadow_banned" type="checkbox"{if $edit_user->is_shadow_banned} checked{/if}><span class="switch-toggle"></span>账户异常状态（Shadow Banned）
                                </label>
                            </div>
                        </div>
                        <div class="form-group form-group-label">
                            <div class="checkbox switch">
                                <label for="is_banned">
                                    <input class="access-hide" id="is_banned" type="checkbox"{if $edit_user->isBanned()} checked{/if}><span class="switch-toggle"></span>封禁用户
                                </label>
                            </div>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="banned_reason">手动封禁理由</label>
                            <textarea class="form-control maxwidth-edit" id="banned_reason" rows="3">{$edit_user->banned_reason}</textarea>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="remark">账户备注（仅管理员可见）</label>
                            <textarea class="form-control maxwidth-edit" id="remark" rows="3">{$edit_user->remark}</textarea>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <button class="btn btn-block btn-brand" id="save_changes" type="button">保存</button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

<script>
    document.getElementById('save_changes').addEventListener('click', function () {
        request('PUT', '/admin/user/{$edit_user->id}', changedFields([
            {foreach $update_field as $key}
            '{$key}',
            {/foreach}
            'is_admin',
            'is_shadow_banned',
            'is_banned'
        ]), () => setTimeout(() => location.href = document.referrer, {$config['jump_delay']}));
    });
</script>
