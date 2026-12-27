{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">流量倍率</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">每小时流量倍率</p>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="node">节点</label>
                            <select class="form-control maxwidth-edit" id="node" name="node_id"
                                    {if $node_list[0]['id'] !== 0}hx-post="/user/rate" hx-swap="none" hx-trigger="load, change"{/if}>
                                {foreach $node_list as $node}
                                    <option value="{$node['id']}">{$node['name']}</option>
                                {/foreach}
                            </select>
                        </div>
                        <p id="rate-note"></p>
                        <div class="chart-scroll">
                            <div id="rate-chart"></div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}

{literal}
    <script>
        document.body.addEventListener('drawChart', function (evt) {
            document.getElementById('rate-note').textContent = evt.detail.note;
            const hours = evt.detail.data.map((_, hour) => String(hour).padStart(2, '0'));
            drawBarChart(document.getElementById('rate-chart'), hours, evt.detail.data, '倍');
        });
    </script>
{/literal}
