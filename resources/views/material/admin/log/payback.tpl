{$url = '/admin/payback/ajax'}
{if $ref_by > 0}
    {$url = "{$url}?ref_by={$ref_by}"}
{/if}
{include file='admin/log/table.tpl' title='返利记录' url=$url data_src='paybacks.data' server_side=true unsortable=[]}
