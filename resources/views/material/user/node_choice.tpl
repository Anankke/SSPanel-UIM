<div class="node-choice" id="node-choice">
    <p>订阅里放哪些节点</p>
    <div class="node-choice-options">
        <a class="btn-dl"{if $node_choice->only->isAll()} aria-current="true"{/if} href="/user#node-choice">全部（{$node_choice->total} 个）</a>
        {if $node_choice->daily !== null}
            <a class="btn-dl"{if $node_choice->daily.is_chosen} aria-current="true"{/if}
               href="/user?only={$node_choice->daily.value}#node-choice">日常，{$node_choice->daily.text}（{$node_choice->daily.count} 个）</a>
        {/if}
        {if $node_choice->regions !== []}
            <details{if $node_choice->isPicked()} open{/if}>
                <summary class="btn-dl"{if $node_choice->isPicked()} aria-current="true"{/if}>自己选 <i class="icon">expand_more</i></summary>
                <form method="get" action="/user#node-choice">
                    {function name=node_words title='' words=[]}
                        <fieldset>
                            <legend>{$title}</legend>
                            {foreach $words as $word}
                                <label class="btn-dl"><input type="checkbox" name="only[]" value="{$word.value}"{if $word.is_chosen} checked{/if}> {$word.text} <small>{$word.count}</small></label>
                            {/foreach}
                        </fieldset>
                    {/function}
                    {node_words title='地区' words=$node_choice->regions}
                    {if $node_choice->rates !== []}
                        <fieldset>
                            <legend><label for="node-rate">最高倍率</label></legend>
                            <select class="form-control maxwidth-edit" id="node-rate" name="only[]">
                                <option value="">不限</option>
                                {foreach $node_choice->rates as $rate}
                                    <option value="{$rate.value}"{if $rate.is_chosen} selected{/if}>{$rate.text}（{$rate.count} 个）</option>
                                {/foreach}
                            </select>
                        </fieldset>
                    {/if}
                    {if $node_choice->tags !== []}
                        {node_words title='标签' words=$node_choice->tags}
                    {/if}
                    <button class="btn btn-brand" type="submit">就用这些</button>
                </form>
            </details>
        {/if}
    </div>
    {if $node_choice->isEmpty()}
        <p>没有符合的节点，放宽一点再试。<a href="/user#node-choice">改回全部</a></p>
    {elseif ! $node_choice->only->isAll()}
        <p>下面的复制和一键导入都按这个来：{$node_choice->text()}，共 {$node_choice->chosen->count()} 个。节点有增减，更新订阅会跟着变。{if $node_choice->chosen->count() < 3}只有 {$node_choice->chosen->count()} 个，都坏了就没得换，建议放宽一点。{/if}</p>
    {/if}
    {if $node_choice->has_high_rates}
        <p>Shadowrocket、Loon、Quantumult X、v2rayN 没有分组，自动挑的时候高倍节点也在里面，建议用「日常」。</p>
    {/if}
</div>
