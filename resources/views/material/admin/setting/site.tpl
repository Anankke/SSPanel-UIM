{$settings = []}
{$update_field = []}
{foreach $fields as $class_fields}
    {foreach $class_fields as $item => $field}
        {$settings[$item] = $field.value}
        {$update_field[] = $item}
    {/foreach}
{/foreach}
{include file='admin/setting/header.tpl' title='站点设置' tabs=$tabs}

{foreach $tabs as $class => $tab}
    <div class="tab-pane fade{if $tab@first} active in{/if}" id="{$class}">
        {foreach $fields[$class] as $item => $field}
            {if $field.options !== []}
                {include file='admin/setting/select.tpl' id=$item label=$field.label options=$field.options}
            {elseif $field.type === 'array'}
                <div class="form-group form-group-label">
                    <label class="floating-label" for="{$item}">{$field.label}</label>
                    <textarea class="form-control maxwidth-edit" id="{$item}" rows="3">{$field.value}</textarea>
                </div>
            {elseif $field.type === 'int'}
                {include file='admin/setting/input.tpl' id=$item label=$field.label type='number'}
            {else}
                {include file='admin/setting/input.tpl' id=$item label=$field.label}
            {/if}
        {/foreach}
    </div>
{/foreach}

{include file='admin/setting/footer.tpl' url='/admin/setting/site'}
