<div class="form-group form-group-label">
    <label class="floating-label" for="{$id}">{$label}</label>
    <select class="form-control maxwidth-edit" id="{$id}">
        {foreach $options|default:['关闭', '开启'] as $value => $name}
            <option value="{$value}"{if $settings[$id] == $value} selected{/if}>{$name}</option>
        {/foreach}
    </select>
    {if ! empty($guide)}
        <p class="form-control-guide"><i class="material-icons">info</i>{$guide}</p>
    {/if}
</div>
