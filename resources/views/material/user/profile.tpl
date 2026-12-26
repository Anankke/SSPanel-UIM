{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">账户信息</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="row">
                <div class="col-xx-12 col-sm-5">
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">我的账户</p>
                                <dl class="detail-list">
                                    <dt>账户邮箱</dt>
                                    <dd>{$user->email}</dd>
                                    <dt>用户名</dt>
                                    <dd>{$user->user_name}</dd>
                                    <dt>账户注册时间</dt>
                                    <dd>{$user->reg_date}</dd>
                                    <dt>账户累计使用流量</dt>
                                    <dd>{$user->totalTraffic()}</dd>
                                </dl>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-sm-7">
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">当前在线 IP</p>
                                <div class="table-responsive table-user">
                                    <table class="table table-hover">
                                        <tr>
                                            <th>IP</th>
                                            {if $show_ip_location}<th>IP 归属地</th>{/if}
                                            <th>节点名称</th>
                                            <th>最后在线时间</th>
                                        </tr>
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
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            {if $public_setting['subscribe_log']}
                <div class="card">
                    <div class="card-main">
                        <div class="card-inner">
                            <p class="card-heading">最近 10 次订阅记录</p>
                            <div class="table-responsive table-user">
                                <table class="table table-hover">
                                    <tr>
                                        <th>类型</th>
                                        <th>UA</th>
                                        <th>IP</th>
                                        {if $show_ip_location}<th>IP 归属地</th>{/if}
                                        <th>时间</th>
                                    </tr>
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
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            {/if}
            {if $public_setting['login_log']}
                <div class="card">
                    <div class="card-main">
                        <div class="card-inner">
                            <p class="card-heading">最近 10 次成功登录记录</p>
                            <div class="table-responsive table-user">
                                <table class="table table-hover">
                                    <tr>
                                        <th>IP</th>
                                        {if $show_ip_location}<th>IP 归属地</th>{/if}
                                        <th>时间</th>
                                    </tr>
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
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            {/if}
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
