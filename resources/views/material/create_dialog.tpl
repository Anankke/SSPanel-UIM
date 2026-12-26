<dialog class="modal-dialog modal-form" id="create-dialog">
    <div class="modal-content">
        <div class="modal-heading">
            <a class="modal-close" data-dismiss="modal">×</a>
            <h2 class="modal-title">{$title}</h2>
        </div>
        <div class="modal-inner">
            {foreach $details['create_dialog'] as $field}
                <div class="form-group form-group-label">
                    <label class="floating-label" for="{$field['id']}">{$field['info']}</label>
                    {if $field['type'] === 'input'}
                        <input class="form-control maxwidth-edit" id="{$field['id']}" type="text"
                               placeholder="{$field['placeholder']|default:''}">
                    {elseif $field['type'] === 'textarea'}
                        <textarea class="form-control maxwidth-edit" id="{$field['id']}" rows="{$field['rows']}"
                                  placeholder="{$field['placeholder']|default:''}"></textarea>
                    {elseif $field['type'] === 'select'}
                        <select class="form-control maxwidth-edit" id="{$field['id']}">
                            {foreach $field['select'] as $key => $value}
                                <option value="{$key}">{$value}</option>
                            {/foreach}
                        </select>
                    {/if}
                </div>
            {/foreach}
        </div>
        <div class="modal-footer">
            <p class="text-right">
                <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                <button class="btn btn-flat btn-brand-accent" data-dismiss="modal" id="create-button" type="button">添加</button>
            </p>
        </div>
    </div>
</dialog>
