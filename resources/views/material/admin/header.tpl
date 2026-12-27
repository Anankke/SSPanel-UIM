<!DOCTYPE html>
<html lang="{$config['locale']|replace:'_':'-'}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#24292e">
    <title>{$config['appName']}</title>
    {include file='favicon.tpl'}
    <link href="/theme/material/css/base.min.css" rel="stylesheet">
    <link href="/theme/material/css/theme.css" rel="stylesheet">
    <link href="/theme/material/css/admin.css" rel="stylesheet">
    {if $user->is_dark_mode}
        <link href="/theme/material/css/dark.css" rel="stylesheet"{if $user->is_dark_mode === 2} media="(prefers-color-scheme: dark)"{/if}>
    {/if}
    <script src="/assets/js/fuck.min.js"></script>
    <script src="/theme/material/js/htmx.min.js"></script>
</head>

<body class="page-brand{if $user->is_dark_mode} dark{/if}">
<header class="header header-red header-transparent header-waterfall ui-header">
    <ul class="nav nav-list pull-left">
        <li>
            <a data-toggle="menu" href="#ui_menu" aria-label="菜单">
                <span class="icon icon-lg">menu</span>
            </a>
        </li>
    </ul>
    <ul class="nav nav-list pull-right">
        <li class="dropdown margin-right">
            <a class="dropdown-toggle padding-left-no padding-right-no" data-toggle="dropdown" href="#">
                <span class="access-hide">{$user->user_name}</span>
                <span class="avatar avatar-sm"><img src="{$user->dice_bear}" alt="" onerror="this.outerHTML = '<i class=&quot;icon icon-lg text-white&quot;>person</i>'"></span>
            </a>
            <ul class="dropdown-menu dropdown-menu-right">
                <li>
                    <a href="/user"><span class="icon icon-lg margin-right">account_box</span>用户中心</a>
                </li>
                {if $user->is_dark_mode !== 0}
                    <li>
                        <a href="#" hx-post="/user/edit/theme_mode" hx-swap="none"
                           hx-vals='js:{ theme_mode: 0 }'><span class="icon icon-lg margin-right">light_mode</span>浅色模式</a>
                    </li>
                {/if}
                {if $user->is_dark_mode !== 1}
                    <li>
                        <a href="#" hx-post="/user/edit/theme_mode" hx-swap="none"
                           hx-vals='js:{ theme_mode: 1 }'><span class="icon icon-lg margin-right">dark_mode</span>深色模式</a>
                    </li>
                {/if}
                <li>
                    <a href="/user/logout"><span class="icon icon-lg margin-right">exit_to_app</span>登出</a>
                </li>
            </ul>
        </li>
    </ul>
</header>
<nav class="menu menu-left nav-drawer nav-drawer-md" id="ui_menu">
    <div class="menu-scroll">
        <div class="menu-content">
            <a class="menu-logo" href="/admin"><i class="icon icon-lg">person_pin</i>&nbsp;管理面板</a>
            <ul class="nav">
                <li>
                    <a data-toggle="collapse" href="#ui_menu_me" aria-expanded="true">我的</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_me">
                        <li><a href="/admin"><i class="icon icon-lg">business_center</i>&nbsp;系统概览</a></li>
                        <li><a href="/admin/announcement"><i class="icon icon-lg">announcement</i>&nbsp;公告管理</a></li>
                        <li><a href="/admin/ticket"><i class="icon icon-lg">question_answer</i>&nbsp;工单管理</a></li>
                        <li><a href="/admin/docs"><i class="icon icon-lg">library_books</i>&nbsp;文档管理</a></li>
                    </ul>
                </li>
                <li>
                    <a data-toggle="collapse" href="#ui_menu_node" aria-expanded="true">节点</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_node">
                        <li><a href="/admin/node"><i class="icon icon-lg">router</i>&nbsp;节点列表</a></li>
                        <li><a href="/admin/online"><i class="icon icon-lg">important_devices</i>&nbsp;在线 IP</a></li>
                    </ul>
                </li>
                <li>
                    <a data-toggle="collapse" href="#ui_menu_user" aria-expanded="true">用户</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_user">
                        <li><a href="/admin/user"><i class="icon icon-lg">supervisor_account</i>&nbsp;用户列表</a></li>
                        <li><a href="/admin/payback"><i class="icon icon-lg">loyalty</i>&nbsp;返利记录</a></li>
                        <li><a href="/admin/subscribe"><i class="icon icon-lg">rss_feed</i>&nbsp;订阅记录</a></li>
                        <li><a href="/admin/login"><i class="icon icon-lg">login</i>&nbsp;登录记录</a></li>
                    </ul>
                </li>
                <li>
                    <a data-toggle="collapse" href="#ui_menu_trade" aria-expanded="true">交易</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_trade">
                        <li><a href="/admin/product"><i class="icon icon-lg">shop</i>&nbsp;商品</a></li>
                        <li><a href="/admin/order"><i class="icon icon-lg">shopping_cart</i>&nbsp;订单</a></li>
                        <li><a href="/admin/invoice"><i class="icon icon-lg">receipt</i>&nbsp;账单</a></li>
                        <li><a href="/admin/coupon"><i class="icon icon-lg">local_offer</i>&nbsp;优惠码</a></li>
                        <li><a href="/admin/giftcard"><i class="icon icon-lg">card_giftcard</i>&nbsp;礼品卡</a></li>
                        <li><a href="/admin/withdrawal"><i class="icon icon-lg">monetization_on</i>&nbsp;提现申请</a></li>
                        <li><a href="/admin/money"><i class="icon icon-lg">account_balance_wallet</i>&nbsp;余额记录</a></li>
                        <li><a href="/admin/gateway"><i class="icon icon-lg">payment</i>&nbsp;支付网关记录</a></li>
                    </ul>
                </li>
                <li>
                    <a data-toggle="collapse" href="#ui_menu_detect" aria-expanded="true">审计</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_detect">
                        <li><a href="/admin/detect"><i class="icon icon-lg">account_balance</i>&nbsp;审计规则</a></li>
                        <li><a href="/admin/detect/log"><i class="icon icon-lg">assignment_late</i>&nbsp;审计记录</a></li>
                        <li><a href="/admin/detect/ban"><i class="icon icon-lg">block</i>&nbsp;审计封禁</a></li>
                    </ul>
                </li>
                <li>
                    <a data-toggle="collapse" href="#ui_menu_setting" aria-expanded="true">设置</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_setting">
                        <li><a href="/admin/setting/site"><i class="icon icon-lg">settings</i>&nbsp;站点</a></li>
                        <li><a href="/admin/setting/billing"><i class="icon icon-lg">attach_money</i>&nbsp;财务</a></li>
                        <li><a href="/admin/setting/email"><i class="icon icon-lg">email</i>&nbsp;邮件</a></li>
                        <li><a href="/admin/setting/support"><i class="icon icon-lg">headset_mic</i>&nbsp;客服</a></li>
                        <li><a href="/admin/setting/captcha"><i class="icon icon-lg">verified_user</i>&nbsp;验证</a></li>
                        <li><a href="/admin/setting/reg"><i class="icon icon-lg">person_add</i>&nbsp;注册</a></li>
                        <li><a href="/admin/setting/ref"><i class="icon icon-lg">group_add</i>&nbsp;邀请</a></li>
                        <li><a href="/admin/setting/im"><i class="icon icon-lg">send</i>&nbsp;IM</a></li>
                        <li><a href="/admin/setting/sub"><i class="icon icon-lg">rss_feed</i>&nbsp;订阅</a></li>
                        <li><a href="/admin/setting/cron"><i class="icon icon-lg">schedule</i>&nbsp;定时任务</a></li>
                        <li><a href="/admin/setting/feature"><i class="icon icon-lg">tune</i>&nbsp;其他设置</a></li>
                        <li><a href="/admin/system"><i class="icon icon-lg">build</i>&nbsp;系统</a></li>
                        <li><a href="/admin/syslog"><i class="icon icon-lg">subject</i>&nbsp;系统日志</a></li>
                    </ul>
                </li>
                <li><a href="/user"><i class="icon icon-lg">person</i>&nbsp;用户中心</a></li>
            </ul>
        </div>
    </div>
</nav>
