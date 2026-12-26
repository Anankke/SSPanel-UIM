{include file='admin/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">订阅模板</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">本站自己的部分和默认模板的差别</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-cards">
                {foreach $differences as $name => $lines}
                    <div class="col-12">
                        <div class="card">
                            <div class="card-header">
                                <h3 class="card-title">{$name}</h3>
                            </div>
                            <pre class="m-0 rounded-0">{foreach $lines as $line}<span class="{$line.color}">{$line.text}</span>
{/foreach}</pre>
                        </div>
                    </div>
                {foreachelse}
                    <div class="col-12">
                        <div class="card card-body">全部用默认模板</div>
                    </div>
                {/foreach}
            </div>
        </div>
    </div>

    {include file='admin/footer.tpl'}
