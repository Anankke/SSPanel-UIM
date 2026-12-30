{include file='admin/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title my-3">工单回复</span>
                    </h2>
                    <div class="page-pretitle">
                        <span class="home-subtitle">你可以在这里查看历史消息并添加回复</span>
                    </div>
                </div>
                <div class="col-auto">
                    <div class="btn-list">
                        {if $ticket->status !== 'closed'}
                        <button href="#" class="btn btn-red" data-bs-toggle="modal"
                                data-bs-target="#close_ticket_confirm_dialog">
                            <i class="icon ti ti-x"></i>
                            关闭
                        </button>
                        {/if}
                        <button href="#" class="btn btn-primary" hx-post="/admin/ticket/{$ticket->id}/llm_reply"
                                hx-swap="none" hx-disabled-elt="this">
                            <i class="icon ti ti-robot"></i>
                            LLM 回复
                        </button>
                        <button href="#" class="btn btn-primary" data-bs-toggle="modal"
                                data-bs-target="#add-reply">
                            <i class="icon ti ti-plus"></i>
                            回复
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            {if $untold !== ''}
            <div class="alert alert-warning" role="alert">{$untold}</div>
            {* The next reply reloads the page, which would show it again. *}
            <script>history.replaceState(null, '', location.pathname);</script>
            {/if}
            <div class="row row-cards">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <div class="h1 my-2 mb-3">#{$ticket->id} {$ticket->title}</div>
                            {if $ticket_user !== null}
                            <div class="datagrid">
                                <div class="datagrid-item">
                                    <div class="datagrid-title">用户</div>
                                    <div class="datagrid-content">
                                        <a href="/admin/user/{$ticket_user->id}/edit">#{$ticket_user->id} {$ticket_user->email}</a>
                                    </div>
                                </div>
                                <div class="datagrid-item">
                                    <div class="datagrid-title">等级</div>
                                    <div class="datagrid-content">{$ticket_user->class}（{$ticket_user->class_expire} 到期）</div>
                                </div>
                                <div class="datagrid-item">
                                    <div class="datagrid-title">已用流量 / 总流量</div>
                                    <div class="datagrid-content">{$ticket_user->usedTraffic()} / {$ticket_user->enableTraffic()}</div>
                                </div>
                                <div class="datagrid-item">
                                    <div class="datagrid-title">累计付款</div>
                                    <div class="datagrid-content">{$paid} 元</div>
                                </div>
                            </div>
                            {/if}
                        </div>
                    </div>
                </div>
            </div>
            <div class="row justify-content-center my-3">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <div class="divide-y">
                                {foreach $comments as $comment}
                                <div>
                                    <div class="row">
                                        <div class="col">
                                            <div style="white-space: pre-line">
                                                {$comment->comment}
                                            </div>
                                            <div class="text-secondary my-1">{$comment->commenter_name}
                                                回复于 {$comment->datetime}
                                            </div>
                                        </div>
                                        <div class="col-auto">
                                            <div>
                                                # {$comment->comment_id + 1}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                {/foreach}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal modal-blur fade" id="add-reply" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">添加回复</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <textarea id="reply-comment" class="form-control" rows="12"
                                  placeholder="请输入回复内容"></textarea>
                    </div>
                    <div>
                        <label class="form-label" for="reply-notice">通知</label>
                        <select id="reply-notice" class="form-select" autocomplete="off">
                            <option value="link" selected>只通知，请他登录查看</option>
                            <option value="content">通知里带上内容</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn me-auto" data-bs-dismiss="modal">取消</button>
                    <button class="btn btn-primary" data-bs-dismiss="modal"
                        hx-post="/admin/ticket/{$ticket->id}" hx-swap="none" hx-disabled-elt="this"
                        hx-vals='js:{
                            comment: document.getElementById("reply-comment").value,
                            notice: document.getElementById("reply-notice").value,
                        }'>
                        回复
                    </button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal modal-blur fade" id="close_ticket_confirm_dialog" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">关闭工单</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <p>
                            确认关闭工单？
                        <p>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn me-auto" data-bs-dismiss="modal">取消</button>
                    <button id="confirm_close" type="button" class="btn btn-primary" data-bs-dismiss="modal"
                            hx-post="/admin/ticket/{$ticket->id}/close" hx-swap="none">确认
                    </button>
                </div>
            </div>
        </div>
    </div>

{include file='admin/footer.tpl'}
