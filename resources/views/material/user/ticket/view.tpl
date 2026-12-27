{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">查看工单</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">#{$ticket->id} {$ticket->title}</p>
                        <dl class="detail-list">
                            <dt>工单状态</dt>
                            <dd>{$ticket->status}</dd>
                            <dt>工单类型</dt>
                            <dd>{$ticket->type}</dd>
                            <dt>工单开启时间</dt>
                            <dd>{$ticket->datetime}</dd>
                        </dl>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="reply-comment">回复内容</label>
                            <textarea class="form-control maxwidth-edit" id="reply-comment" rows="8"></textarea>
                            {if $ticket->closed}
                                <p class="form-control-guide">回复后会重新打开</p>
                            {/if}
                        </div>
                        <button class="btn btn-brand" id="reply" type="button"
                                hx-post="/user/ticket/{$ticket->id}" hx-swap="none" hx-disabled-elt="this"
                                hx-vals='js:{ comment: document.getElementById("reply-comment").value }'>回复</button>
                    </div>
                </div>
            </div>
            {for $i = count($comments) - 1 to 0 step -1}
                {$comment = $comments[$i]}
                <div class="card">
                    <aside class="card-side pull-left ticket-author">
                        <i class="icon">{if $comment->commenter_type === 'user'}account_circle{else}support_agent{/if}</i>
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

{include file='user/footer.tpl'}
