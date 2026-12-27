{if $refund !== null}
    <p>
        {if $order->product_type === 'topup'}
            从用户余额扣回 {$refund->full} 元。面板不会把钱退回支付渠道，请到支付渠道退给用户。
        {elseif $refund->unused === null}
            全退 {$refund->full} 元到用户余额。这张订单里没有天数或流量，算不出没用完的部分。
        {else}
            退到用户余额：全退 {$refund->full} 元，只退没用完的 {$refund->unused} 元。
        {/if}
    </p>
    {if $order->product_type !== 'topup'}
        <p>
            {if $starts !== [] || $refund->after->wasChanged()}
                退款后：等级 {$after->class}，{$after->class_expire} 到期，已用 {$after->usedTraffic()}，流量限制 {$after->enableTraffic()}。现在：等级 {$buyer->class}，{$buyer->class_expire} 到期，已用 {$buyer->usedTraffic()}，流量限制 {$buyer->enableTraffic()}。
                {foreach $starts as $start}排着的订单 #{$start} 当场开始。{/foreach}
            {else}
                这张订单给的东西已经用完，或者用户现在的等级不是它给的，所以不改用户的等级和流量。
            {/if}
            {if $refund->had_cleared}买这张时已用流量清过零，退款不恢复。{/if}
        </p>
    {/if}
    {foreach $rewards as $reward}
        <p>同时收回推荐人 #{$reward->ref_by} 的返利 {$reward->ref_get} 元，只退没用完的就按比例收。先扣佣金再扣余额，不够就扣到 0。</p>
    {/foreach}
    <button type="button" class="btn btn-red" hx-post="/admin/order/{$order->id}/refund" hx-swap="none"
            hx-confirm="{if $order->product_type === 'topup'}确认从用户余额扣回 {$refund->full} 元？{else}确认全退 {$refund->full} 元到用户余额？{/if}"
            hx-vals='{ "part": "full" }'>全退 {$refund->full} 元</button>
    {if $refund->unused !== null}
        <button type="button" class="btn btn-primary" hx-post="/admin/order/{$order->id}/refund" hx-swap="none"
                hx-confirm="确认只退没用完的 {$refund->unused} 元到用户余额？"
                hx-vals='{ "part": "unused" }'>只退没用完的 {$refund->unused} 元</button>
    {/if}
{elseif $no_refund !== ''}
    <p>{$no_refund}</p>
{else}
    <p>{if $order->product_type === 'topup'}充值的钱已从用户余额扣回。{else}已退到用户余额，金额见下面的关联账单。{/if}</p>
    {foreach $rewards as $reward}
        <p>推荐人 #{$reward->ref_by} 的返利 {$reward->ref_get} 元，已收回 {$reward->taken_back} 元{if $reward->not_taken_back > 0}，还差 {$reward->not_taken_back} 元扣不到。要追回，请到用户页改他的余额{/if}。</p>
    {/foreach}
{/if}
