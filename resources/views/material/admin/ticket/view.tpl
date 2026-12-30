{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">#{$ticket->id} {$ticket->title}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            {if $untold !== ''}
                <div class="card">
                    <div class="card-main">
                        <div class="card-inner">
                            <p class="text-red" role="alert">{$untold}</p>
                        </div>
                    </div>
                </div>
                {* The next reply reloads the page, which would show it again. *}
                <script>history.replaceState(null, '', location.pathname);</script>
            {/if}
            {if $ticket_user !== null}
                <div class="card">
                    <div class="card-main">
                        <div class="card-inner">
                            <dl class="detail-list">
                                <dt>用户</dt>
                                <dd><a href="/admin/user/{$ticket_user->id}/edit">#{$ticket_user->id} {$ticket_user->email}</a></dd>
                                <dt>等级</dt>
                                <dd>{$ticket_user->class}（{$ticket_user->class_expire} 到期）</dd>
                                <dt>已用流量 / 总流量</dt>
                                <dd>{$ticket_user->usedTraffic()} / {$ticket_user->enableTraffic()}</dd>
                                <dt>累计付款</dt>
                                <dd>{$paid} 元</dd>
                            </dl>
                        </div>
                    </div>
                </div>
            {/if}
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="reply-comment">回复内容</label>
                            <textarea class="form-control maxwidth-edit" id="reply-comment" rows="8"></textarea>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="reply-notice">通知</label>
                            <select class="form-control maxwidth-edit" id="reply-notice" autocomplete="off">
                                <option value="link" selected>只通知，请他登录查看</option>
                                <option value="content">通知里带上内容</option>
                            </select>
                        </div>
                        <div class="button-row">
                            <button class="btn btn-brand" type="button"
                                    hx-post="/admin/ticket/{$ticket->id}" hx-swap="none" hx-disabled-elt="this"
                                    hx-vals='js:{
                                        comment: document.getElementById("reply-comment").value,
                                        notice: document.getElementById("reply-notice").value,
                                    }'>回复</button>
                            <button class="btn btn-brand" type="button"
                                    hx-post="/admin/ticket/{$ticket->id}/llm_reply" hx-swap="none" hx-disabled-elt="this">LLM 回复</button>
                            {if $ticket->status !== 'closed'}
                                <button class="btn btn-brand-accent" id="close-ticket" type="button">关闭</button>
                            {/if}
                        </div>
                    </div>
                </div>
            </div>
            {for $i = count($comments) - 1 to 0 step -1}
                {$comment = $comments[$i]}
                <div class="card">
                    <aside class="card-side pull-left ticket-author">
                        {$commenter_type = $comment->commenter_type|default:''}
                        <i class="icon">{if $commenter_type === 'llm' || $commenter_type === 'admin' || $comment->commenter_name === 'Admin'}support_agent{else}account_circle{/if}</i>
                        <br>
                        {$comment->commenter_name}
                    </aside>
                    <div class="card-main">
                        <div class="card-inner ticket-comment">{$comment->comment}</div>
                        <div class="card-action ticket-meta">{$comment->datetime}<span class="pull-right">#{$comment->comment_id + 1}</span></div>
                    </div>
                </div>
            {/for}
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

{if $ticket->status !== 'closed'}
    <script>
        document.getElementById('close-ticket').addEventListener('click', function () {
            confirmNotice('确认关闭工单？', () => request('POST', '/admin/ticket/{$ticket->id}/close', {}));
        });
    </script>
{/if}
