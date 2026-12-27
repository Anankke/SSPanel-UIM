{foreach ['success', 'fail'] as $type}
<dialog class="modal-dialog modal-xs" id="{$type}-dialog">
    <div class="modal-content">
        <div class="modal-inner">
            <p class="h5 margin-top-sm text-black-hint" id="{$type}-message"></p>
        </div>
        <div class="modal-footer">
            <p class="text-right">
                <button class="btn btn-flat btn-brand-accent" data-dismiss="modal" type="button"
                        id="{$type}-confirm">知道了</button>
            </p>
        </div>
    </div>
</dialog>
{/foreach}
<dialog class="modal-dialog modal-xs" id="notice-dialog">
    <div class="modal-content">
        <div class="modal-inner">
            <p class="h5 margin-top-sm text-black-hint" id="notice-message"></p>
        </div>
        <div class="modal-footer">
            <p class="text-right">
                <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                <button class="btn btn-flat btn-brand-accent" data-dismiss="modal" type="button"
                        id="notice-confirm">确认</button>
            </p>
        </div>
    </div>
</dialog>
