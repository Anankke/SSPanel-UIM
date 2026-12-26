<div class="form-group form-group-label">
    <label class="floating-label" for="{$id}">{$label}</label>
    <input class="form-control maxwidth-edit" id="{$id}" type="{$type|default:'text'}"
           value="{$settings[$id]|default:''}"{if ! empty($disabled)} disabled{/if}>
    {if ! empty($guide)}
        <p class="form-control-guide"><i class="material-icons">info</i>{$guide}</p>
    {/if}
</div>
