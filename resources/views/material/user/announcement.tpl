{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">公告</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <div class="card-table">
                            <div class="table-responsive">
                                <table class="table table-hover table-wrap">
                                    <tr>
                                        <th>ID</th>
                                        <th>日期</th>
                                        <th>内容</th>
                                    </tr>
                                    {foreach $anns as $ann}
                                        <tr>
                                            <td>#{$ann->id}</td>
                                            <td>{$ann->date}</td>
                                            <td class="rich-text">{$ann->content nofilter}</td>
                                        </tr>
                                    {foreachelse}
                                        <tr>
                                            <td colspan="3">暂无公告</td>
                                        </tr>
                                    {/foreach}
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
