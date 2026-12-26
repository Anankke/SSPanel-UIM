{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">订阅模板</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            {foreach $differences as $name => $lines}
                <div class="card">
                    <div class="card-main">
                        <div class="card-inner">
                            <p class="card-heading">{$name}</p>
                            <pre>{foreach $lines as $line}<span class="{$line.color}">{$line.text}</span>
{/foreach}</pre>
                        </div>
                    </div>
                </div>
            {foreachelse}
                <div class="card">
                    <div class="card-main">
                        <div class="card-inner">
                            <p>全部用默认模板</p>
                        </div>
                    </div>
                </div>
            {/foreach}
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}
