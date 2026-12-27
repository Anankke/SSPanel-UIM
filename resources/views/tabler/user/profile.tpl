{include file='user/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">账户信息</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">浏览最近的登录和使用记录</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-deck row-cards">
                <div class="col-sm-6 col-lg-3">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex align-items-center">
                                <div class="subheader">账户邮箱</div>
                            </div>
                            <div class="h1 mb-3">{$user->email}</div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex align-items-center">
                                <div class="subheader">用户名</div>
                            </div>
                            <div class="h1 mb-3">{$user->user_name}</div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex align-items-center">
                                <div class="subheader">账户注册时间</div>
                            </div>
                            <div class="h1 mb-3">{$user->reg_date}</div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex align-items-center">
                                <div class="subheader">账户累计使用流量</div>
                            </div>
                            <div class="h1 mb-3">{$user->totalTraffic()}</div>
                        </div>
                    </div>
                </div>
            </div>
            {if $public_setting['subscribe_log']}
            <div class="row row-deck my-3">
                <div class="col-md-12">
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">最近10次订阅记录</h3>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-vcenter text-nowrap card-table">
                                <thead>
                                    <tr>
                                        <th>类型</th>
                                        <th>UA</th>
                                        <th>IP</th>
                                        {if $show_ip_location}<th>IP归属地</th>{/if}
                                        <th>时间</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {foreach $subs as $sub}
                                    <tr>
                                        <td>{$sub->type}</td>
                                        <td>{$sub->request_user_agent}</td>
                                        <td>{$sub->request_ip}</td>
                                        {if $show_ip_location}<td>{$sub->location}</td>{/if}
                                        <td>{$sub->request_time}</td>
                                    </tr>
                                    {foreachelse}
                                    <tr>
                                        <td colspan="{if $show_ip_location}5{else}4{/if}">暂无订阅记录</td>
                                    </tr>
                                    {/foreach}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            {/if}
            <div class="row row-deck my-3">
                {if $public_setting['login_log']}
                <div class="col-md-6 col-sm-12">
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">最近10次成功登录记录</h3>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-vcenter text-nowrap card-table">
                                <thead>
                                    <tr>
                                        <th>IP</th>
                                        {if $show_ip_location}<th>IP归属地</th>{/if}
                                        <th>时间</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {foreach $logins as $login}
                                    <tr>
                                        <td>{$login->ip}</td>
                                        {if $show_ip_location}<td>{$login->location}</td>{/if}
                                        <td>{$login->datetime}</td>
                                    </tr>
                                    {foreachelse}
                                    <tr>
                                        <td colspan="{if $show_ip_location}3{else}2{/if}">暂无登录记录</td>
                                    </tr>
                                    {/foreach}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                {/if}
                <div class="col-md-6 col-sm-12">
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">当前在线IP</h3>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-vcenter text-nowrap card-table">
                                <thead>
                                    <tr>
                                        <th>IP</th>
                                        {if $show_ip_location}<th>IP归属地</th>{/if}
                                        <th>节点名称</th>
                                        <th>最后在线时间</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {foreach $ips as $ip}
                                    <tr>
                                        <td>{$ip->ip}</td>
                                        {if $show_ip_location}<td>{$ip->location}</td>{/if}
                                        <td>{$ip->node_name}</td>
                                        <td>{$ip->last_time}</td>
                                    </tr>
                                    {foreachelse}
                                    <tr>
                                        <td colspan="{if $show_ip_location}4{else}3{/if}">当前没有在线 IP</td>
                                    </tr>
                                    {/foreach}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

{include file='user/footer.tpl'}
