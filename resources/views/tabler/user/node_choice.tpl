<div class="node-choice mb-4" id="node-choice">
    <h4 class="mb-3">
        <i class="ti ti-filter"></i> 订阅里放哪些节点
    </h4>
    <div class="node-choice-options d-flex flex-wrap gap-2">
        <a class="btn{if $node_choice->only->isAll()} btn-primary{/if}"{if $node_choice->only->isAll()} aria-current="true"{/if} href="/user#node-choice">全部（{$node_choice->total} 个）</a>
        {if $node_choice->daily !== null}
            <a class="btn{if $node_choice->daily.is_chosen} btn-primary{/if}"{if $node_choice->daily.is_chosen} aria-current="true"{/if}
               href="/user?only={$node_choice->daily.value}#node-choice">日常，{$node_choice->daily.text}（{$node_choice->daily.count} 个）</a>
        {/if}
        {if $node_choice->regions !== []}
            <details{if $node_choice->isPicked()} open{/if}>
                <summary class="btn{if $node_choice->isPicked()} btn-primary{/if}">自己选 <i class="ti ti-chevron-down ms-1"></i></summary>
                <form class="mt-2" method="get" action="/user#node-choice">
                    {function name=node_words title='' words=[]}
                        <fieldset class="mb-3">
                            <legend class="form-label">{$title}</legend>
                            <div class="form-selectgroup">
                                {foreach $words as $word}
                                    <label class="form-selectgroup-item">
                                        <input class="form-selectgroup-input" type="checkbox" name="only[]" value="{$word.value}"{if $word.is_chosen} checked{/if}>
                                        <span class="form-selectgroup-label">{$word.text} <small>{$word.count}</small></span>
                                    </label>
                                {/foreach}
                            </div>
                        </fieldset>
                    {/function}
                    {node_words title='地区' words=$node_choice->regions}
                    {if $node_choice->rates !== []}
                        <div class="mb-3">
                            <label class="form-label" for="node-rate">最高倍率</label>
                            <select class="form-select" id="node-rate" name="only[]">
                                <option value="">不限</option>
                                {foreach $node_choice->rates as $rate}
                                    <option value="{$rate.value}"{if $rate.is_chosen} selected{/if}>{$rate.text}（{$rate.count} 个）</option>
                                {/foreach}
                            </select>
                        </div>
                    {/if}
                    {if $node_choice->tags !== []}
                        {node_words title='标签' words=$node_choice->tags}
                    {/if}
                    <button class="btn btn-primary" type="submit">就用这些</button>
                </form>
            </details>
        {/if}
    </div>
    {if $node_choice->isEmpty()}
        <p class="mt-3 mb-0">没有符合的节点，放宽一点再试。<a href="/user#node-choice">改回全部</a></p>
    {elseif ! $node_choice->only->isAll()}
        <p class="mt-3 mb-0">下面的复制和一键导入都按这个来：{$node_choice->text()}，共 {$node_choice->chosen->count()} 个。节点有增减，更新订阅会跟着变。{if $node_choice->chosen->count() < 3}只有 {$node_choice->chosen->count()} 个，都坏了就没得换，建议放宽一点。{/if}</p>
    {/if}
    {if $node_choice->has_high_rates}
        <p class="mt-3 mb-0">Shadowrocket、Loon、Quantumult X、v2rayN 没有分组，自动挑的时候高倍节点也在里面，建议用「日常」。</p>
    {/if}
</div>
