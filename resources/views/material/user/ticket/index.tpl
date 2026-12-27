{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">工单</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <button class="btn btn-brand" type="button" data-toggle="modal"
                                data-target="#create-ticket"><span class="icon">add</span>&nbsp;创建工单</button>
                    </div>
                    <div class="card-inner">
                        <div class="table-responsive table-user">
                            <table class="table table-hover">
                                <tr>
                                    <th>ID</th>
                                    <th>工单标题</th>
                                    <th>工单状态</th>
                                    <th>工单类型</th>
                                    <th>发起日期</th>
                                    <th>操作</th>
                                </tr>
                                {foreach $tickets as $ticket}
                                    <tr>
                                        <td>#{$ticket->id}</td>
                                        <td class="cell-title"><a href="/user/ticket/{$ticket->id}/view">{$ticket->title}</a></td>
                                        <td>{$ticket->status}</td>
                                        <td>{$ticket->type}</td>
                                        <td>{$ticket->datetime}</td>
                                        <td><a class="btn btn-brand" href="/user/ticket/{$ticket->id}/view">查看</a></td>
                                    </tr>
                                {foreachelse}
                                    <tr>
                                        <td colspan="6">没有任何工单</td>
                                    </tr>
                                {/foreach}
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <dialog class="modal-dialog modal-form" id="create-ticket">
                <div class="modal-content">
                    <div class="modal-heading">
                        <a class="modal-close" data-dismiss="modal">×</a>
                        <h2 class="modal-title">创建工单</h2>
                    </div>
                    <div class="modal-inner">
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="ticket-type">工单类型</label>
                            <select class="form-control maxwidth-edit" id="ticket-type">
                                <option value="">请选择工单类型</option>
                                <option value="howto">使用</option>
                                <option value="billing">财务</option>
                                <option value="account">账户</option>
                                <option value="other">其他</option>
                            </select>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="ticket-title">工单主题</label>
                            <input class="form-control maxwidth-edit" id="ticket-title" type="text">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="ticket-comment">工单内容</label>
                            <textarea class="form-control maxwidth-edit" id="ticket-comment" rows="8"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <p class="text-right">
                            <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                            <button class="btn btn-flat btn-brand-accent" data-dismiss="modal" id="create-ticket-button"
                                    type="button" hx-post="/user/ticket" hx-swap="none"
                                    hx-vals='js:{
                                        title: document.getElementById("ticket-title").value,
                                        comment: document.getElementById("ticket-comment").value,
                                        type: document.getElementById("ticket-type").value
                                    }'>创建</button>
                        </p>
                    </div>
                </div>
            </dialog>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
