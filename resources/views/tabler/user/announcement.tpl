{include file='user/header.tpl'}

<style>
/* Not table-mobile-md, which would take the tables in an announcement apart as well */
@media (max-width: 767.98px) {
    .announcements,
    .announcements > tbody,
    .announcements > tbody > tr,
    .announcements > tbody > tr > td {
        display: block;
    }

    .announcements > thead {
        display: none;
    }

    .announcements > tbody > tr {
        border-bottom: var(--tblr-border-width) var(--tblr-border-style) var(--tblr-table-border-color);
    }

    .announcements > tbody > tr > td {
        padding: var(--tblr-table-cell-padding-y) var(--tblr-table-cell-padding-x) !important;
        border: none;
        overflow-x: auto;
    }

    .announcements > tbody > tr > td[data-label]::before {
        display: block;
        color: var(--tblr-secondary);
        font-size: 0.75rem;
        font-weight: var(--tblr-font-weight-medium);
        letter-spacing: 0.04em;
        line-height: 1rem;
        content: attr(data-label);
    }
}
</style>

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">站点公告</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">管理员发布的所有公告</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-deck row-cards">
                <div class="col-sm-12 col-lg-12">
                    <div class="card">
                        <div class="table-responsive">
                            <table class="table table-vcenter card-table announcements">
                                <thead>
                                <tr>
                                    <th>公告ID</th>
                                    <th>发布日期</th>
                                    <th>公告内容</th>
                                </tr>
                                </thead>
                                <tbody>
                                {foreach $anns as $ann}
                                    <tr>
                                        <td data-label="公告ID">{$ann->id}</td>
                                        <td data-label="发布日期">{$ann->date}</td>
                                        <td data-label="公告内容">{$ann->content nofilter}</td>
                                    </tr>
                                {foreachelse}
                                    <tr>
                                        <td colspan="3">暂无公告</td>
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
