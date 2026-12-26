<!DOCTYPE html>
<html lang="{$config['locale']|replace:'_':'-'}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#24292e">
    <meta name="referrer" content="never">
    <title>{$config['appName']}</title>
    {include file='favicon.tpl'}
    <link href="/theme/material/css/base.min.css" rel="stylesheet">
    <link href="/theme/material/css/theme.css" rel="stylesheet">
    <link href="/theme/material/css/store.css" rel="stylesheet">
    <link href="/theme/material/css/user.css" rel="stylesheet">
    {if $user->is_dark_mode}
        <link href="/theme/material/css/dark.css" rel="stylesheet"{if $user->is_dark_mode === 2} media="(prefers-color-scheme: dark)"{/if}>
    {/if}
    <script src="/assets/js/fuck.min.js"></script>
    <script src="/theme/material/js/htmx.min.js"></script>
</head>

<body class="page-orange{if $user->is_dark_mode} dark{/if}">
<header class="header header-orange header-transparent header-waterfall ui-header">
    <ul class="nav nav-list pull-left">
        <li>
            <a data-toggle="menu" href="#ui_menu" aria-label="菜单">
                <span class="icon icon-lg text-white">menu</span>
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
            <a class="menu-logo" href="/"><i class="icon icon-lg">language</i>&nbsp;{$config['appName']}</a>
            <ul class="nav">
                <li>
                    <a data-toggle="collapse" href="#ui_menu_me" aria-expanded="true">我的</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_me">
                        <li><a href="/user"><i class="icon icon-lg">account_balance_wallet</i>&nbsp;用户中心</a></li>
                        <li><a href="/user/profile"><i class="icon icon-lg">account_box</i>&nbsp;账户信息</a></li>
                        <li><a href="/user/edit"><i class="icon icon-lg">sync_problem</i>&nbsp;资料编辑</a></li>
                        {if $public_setting['enable_ticket']}
                            <li><a href="/user/ticket"><i class="icon icon-lg">question_answer</i>&nbsp;工单系统</a></li>
                        {/if}
                        <li><a href="/user/invite"><i class="icon icon-lg">loyalty</i>&nbsp;邀请链接</a></li>
                    </ul>
                </li>
                <li>
                    <a data-toggle="collapse" href="#ui_menu_use" aria-expanded="true">使用</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_use">
                        <li><a href="/user/server"><i class="icon icon-lg">airplanemode_active</i>&nbsp;节点列表</a></li>
                        <li><a href="/user/rate"><i class="icon icon-lg">network_check</i>&nbsp;流量倍率</a></li>
                        <li><a href="/user/announcement"><i class="icon icon-lg">announcement</i>&nbsp;网站公告</a></li>
                        {if $public_setting['display_docs'] &&
                        (! $public_setting['display_docs_only_for_paid_user'] || $user->class !== 0)}
                            <li><a href="/user/docs"><i class="icon icon-lg">start</i>&nbsp;使用教程</a></li>
                        {/if}
                    </ul>
                </li>
                <li>
                    <a data-toggle="collapse" href="#ui_menu_detect" aria-expanded="true">审计</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_detect">
                        <li><a href="/user/detect"><i class="icon icon-lg">account_balance</i>&nbsp;审计规则</a></li>
                        {if $public_setting['display_detect_log']}
                            <li><a href="/user/detect/log"><i class="icon icon-lg">assignment_late</i>&nbsp;审计记录</a></li>
                        {/if}
                    </ul>
                </li>
                <li>
                    <a data-toggle="collapse" href="#ui_menu_shop" aria-expanded="true">商店</a>
                    <ul class="menu-collapse collapse in" id="ui_menu_shop">
                        <li><a href="/user/money"><i class="icon icon-lg">code</i>&nbsp;充值</a></li>
                        <li><a href="/user/product"><i class="icon icon-lg">shop</i>&nbsp;套餐购买</a></li>
                        <li><a href="/user/order"><i class="icon icon-lg">shopping_cart</i>&nbsp;购买记录</a></li>
                        <li><a href="/user/invoice"><i class="icon icon-lg">receipt</i>&nbsp;账单</a></li>
                    </ul>
                </li>
                {if $user->is_admin}
                    <li><a href="/admin"><i class="icon icon-lg">person_pin</i>&nbsp;管理面板</a></li>
                {/if}
            </ul>
        </div>
    </div>
</nav>
