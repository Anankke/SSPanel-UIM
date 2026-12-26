{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">汇总</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card margin-bottom-no">
                <div class="card-main">
                    <div class="card-inner">
                        <p>
                            今日流水：￥{$today_income}<br>
                            昨日流水：￥{$yesterday_income}<br>
                            这月流水：￥{$this_month_income}<br>
                            总共流水：￥{$total_income}
                        </p>
                    </div>
                </div>
            </div>
            <div class="ui-card-wrap">
                <div class="row">
                    <div class="col-xx-12 col-sm-6">
                        <div class="card">
                            <div class="card-main">
                                <div class="card-inner">
                                    <p class="card-heading">用户签到情况（总用户 {$total_user} 人）</p>
                                    <div class="donut" id="check-in"></div>
                                </div>
                            </div>
                        </div>
                        <div class="card">
                            <div class="card-main">
                                <div class="card-inner">
                                    <p class="card-heading">闲置账户</p>
                                    <div class="donut" id="user-inactive"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-xx-12 col-sm-6">
                        <div class="card">
                            <div class="card-main">
                                <div class="card-inner">
                                    <p class="card-heading">节点在线情况（节点数 {$total_node} 个）</p>
                                    <div class="donut" id="node-online"></div>
                                </div>
                            </div>
                        </div>
                        <div class="card">
                            <div class="card-main">
                                <div class="card-inner">
                                    <p class="card-heading">流量用量</p>
                                    <div class="donut" id="traffic-usage"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

<script>
    (function () {
        function drawDonut(id, items) {
            const total = items.reduce((sum, item) => sum + item.value, 0);
            const ring = document.createElement('div');
            const legend = document.createElement('ul');
            let end = 0;

            const stops = items.map((item) => {
                const start = end;
                const percent = total === 0 ? 0 : item.value / total * 100;
                const row = document.createElement('li');
                const dot = document.createElement('i');

                end += percent;
                dot.style.background = item.color;
                row.append(dot, item.label + ' ' + percent.toFixed(2) + '% ' + item.amount);
                legend.append(row);

                return item.color + ' ' + start + '% ' + end + '%';
            });

            ring.className = 'donut-ring';
            ring.style.background = total === 0 ? '#ddd' : 'conic-gradient(' + stops.join(', ') + ')';
            document.getElementById(id).append(ring, legend);
        }

        const count = (label, value, unit, color) => ({ label: label, value: value, amount: value + ' ' + unit, color: color });

        drawDonut('check-in', [
            count('没有签到', {$total_user-$checkin_user}, '人', '#5e72e4'),
            count('曾经签到', {$checkin_user-$today_checkin_user}, '人', '#54aff9'),
            count('今日签到', {$today_checkin_user}, '人', '#fb8c00')
        ]);
        drawDonut('node-online', [
            count('在线', {$alive_node}, '个', '#4fd69c'),
            count('离线', {$total_node-$alive_node}, '个', '#ea4c4c')
        ]);
        drawDonut('user-inactive', [
            count('闲置账户', {$inactive_user}, '人', '#fb8c00'),
            count('活动账户', {$active_user}, '人', '#4fd69c')
        ]);
        drawDonut('traffic-usage', [
            { label: '今日已用', value: {$raw_today_traffic}, amount: {$today_traffic|js nofilter}, color: '#5e72e4' },
            { label: '过去已用', value: {$raw_last_traffic}, amount: {$last_traffic|js nofilter}, color: '#54aff9' },
            { label: '剩余流量', value: {$raw_unused_traffic}, amount: {$unused_traffic|js nofilter}, color: '#4fd69c' }
        ]);
    })();
</script>
