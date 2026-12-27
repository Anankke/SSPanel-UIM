{include file='user/header.tpl'}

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
                            <table class="table table-vcenter card-table">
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
                                        <td>{$ann->id}</td>
                                        <td>{$ann->date}</td>
                                        <td>{$ann->content nofilter}</td>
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
