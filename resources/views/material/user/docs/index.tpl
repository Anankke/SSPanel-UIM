{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">使用教程</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <div class="tile-wrap">
                            {foreach $docs as $doc}
                                <a class="tile" href="/user/docs/{$doc->id}/view">
                                    <div class="tile-side pull-left">
                                        <div class="avatar avatar-sm"><span class="icon">description</span></div>
                                    </div>
                                    <div class="tile-inner node-line">
                                        <strong>{$doc->title}</strong>
                                        <span class="text-black-hint">{$doc->date}</span>
                                    </div>
                                </a>
                            {foreachelse}
                                <p>暂无教程</p>
                            {/foreach}
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
