<?php

declare(strict_types=1);

namespace App\Services\Import;

use Illuminate\Support\Collection;
use stdClass;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_values;
use function in_array;
use function intdiv;
use function md5;
use function sprintf;
use function str_replace;
use function strtolower;
use function strtr;
use function trim;

/**
 * A site that runs Xboard, which keeps its settings in the database and all nodes in one table.
 */
final class Xboard extends V2boardFamily
{
    private const NO_LIMIT = '不限制';
    private const EXPIRED = 2;
    private const DISABLED = 3;
    private const TO_THE_BALANCE = 1;
    private const OTHER_TEMPLATES = ['clash' => '旧内核的 Clash', 'stash' => 'Stash', 'singbox' => 'sing-box'];
    // Its own ones are in the table too. The MD5 of all that it ever had, until d826a3b.
    private const SHIPPED_TEMPLATES = [
        '9e95c062c2ca7852a4e675b7a50beb18',
        '7478d3d766f50a6ac3f0b36889bc96e3',
        '5f327099c31dc749f4abc6050a786fa7',
        '26957654fb12385cdf20c8d971d38e86',
        '1a331791b61f7f63d5fd2ac07bc86be5',
        'f065dc1f91b26ec364c86eb410d779b9',
        'c67e10421b750b60b769384726e3126d',
        '6bc3045e4fb442545ebb67cd7ef5a038',
        'f26e12261f856d015e8b87fcc52233b0',
        '065c9adf6711386083e3fb1c1b9cd5cb',
        '671667312f49e69bf18ccaaf41fd2fbd',
        '728418c948b616f119dcd8984d889968',
    ];

    /**
     * Its other path, with the token in the query, is the one that every V2Board has.
     */
    public function subscribePath(): string
    {
        return '/' . trim((string) $this->config['subscribe_path'], '/') . '/{token}';
    }

    public function giftCards(): array
    {
        return array_values($this->giftCardRows()->filter(self::isPlainGiftCard(...))->map(static fn (stdClass $row): OldGiftCard => new OldGiftCard(
            strtolower(trim($row->code)),
            intdiv((int) self::decode($row->rewards)['balance'], 100),
            (int) $row->created_at,
        ))->all());
    }

    public function templates(): OldTemplates
    {
        $own = array_filter($this->templates, static function (?string $template): bool {
            $template = trim(str_replace("\r\n", "\n", (string) $template));

            return $template !== '' && ! in_array(md5($template), self::SHIPPED_TEMPLATES, true);
        });
        $clash = $own['clashmeta'] ?? $own['clash'] ?? null;
        $others = array_filter($own, static fn (?string $template): bool => $template !== $clash);

        return new OldTemplates(
            $clash,
            $own['surge'] ?? null,
            $own['surfboard'] ?? null,
            array_values(array_intersect_key(self::OTHER_TEMPLATES, $others))
        );
    }

    public function leftBehind(): array
    {
        return array_filter([
            ...parent::leftBehind(),
            '按时段变的节点倍率（新站一直用平时的那个）' => $this->db->table('v2_server')->where('rate_time_enable', true)->count(),
            '启用着的插件（不算支付）' => $this->db->table('v2_plugins')->where('is_enabled', true)->where('type', 'feature')->count(),
        ]);
    }

    public function warnings(): array
    {
        $by_machine = $this->db->table('v2_server')->whereNotNull('machine_id')->where('enabled', true)->count();

        return $by_machine === 0 ? parent::warnings() : [
            $by_machine . ' 个节点的后端是按机器连面板的（machine_id 加机器自己的令牌），新站只认按节点连的，这些后端要改成填 node_id 和 server_token',
            ...parent::warnings(),
        ];
    }

    protected function defaults(): array
    {
        return ['app_name' => 'XBoard', 'reset_traffic_method' => self::DAY_OF_EXPIRY, 'subscribe_path' => 's', 'remind_mail_enable' => 0];
    }

    protected function nodeRows(): V2boardNodes
    {
        return XboardNodes::of($this->db);
    }

    /**
     * In yuan, while its orders are in cents. The page of the plan does not show a price of nothing.
     */
    protected function prices(stdClass $plan): array
    {
        return array_map(
            static fn (mixed $price): string => sprintf('%.2F', $price),
            array_filter(self::decode($plan->prices), static fn (mixed $price): bool => (float) $price > 0)
        );
    }

    protected function nextReset(stdClass $user, int $expires_at): ?int
    {
        return $user->next_reset_at === null ? null : (int) $user->next_reset_at;
    }

    protected function otherGiftCards(): int
    {
        return $this->giftCardRows()->reject(self::isPlainGiftCard(...))->count();
    }

    protected function describe(stdClass $plan): string
    {
        return strtr((string) $plan->content, [
            '{{transfer}}' => (string) $plan->transfer_enable,
            '{{speed}}' => (string) ($plan->speed_limit ?? self::NO_LIMIT),
            '{{devices}}' => (string) ($plan->device_limit ?? self::NO_LIMIT),
            '{{reset_method}}' => match ($this->resetMethod($plan)) {
                self::FIRST_OF_MONTH => '每月 1 号',
                self::DAY_OF_EXPIRY => '按月',
                self::FIRST_OF_YEAR => '每年 1 月 1 日',
                self::DATE_OF_EXPIRY => '按年',
                default => '不重置',
            },
        ]);
    }

    /**
     * @return Collection<int, stdClass> codes that somebody can still use, with what is on their template
     */
    private function giftCardRows(): Collection
    {
        return $this->db->table('v2_gift_card_code')
            ->join('v2_gift_card_template', 'v2_gift_card_template.id', '=', 'v2_gift_card_code.template_id')
            ->where('v2_gift_card_template.status', 1)
            ->whereNotIn('v2_gift_card_code.status', [self::EXPIRED, self::DISABLED])
            ->whereColumn('usage_count', '<', 'max_usage')
            ->orderBy('v2_gift_card_code.id')
            ->get(['code', 'type', 'rewards', 'conditions', 'limits', 'special_config', 'expires_at', 'usage_count', 'max_usage', 'v2_gift_card_code.created_at'])
            ->filter(fn (stdClass $row): bool => $row->expires_at === null || (int) $row->expires_at > $this->now);
    }

    private static function isPlainGiftCard(stdClass $row): bool
    {
        $rewards = array_filter(self::decode($row->rewards));
        $conditions = self::decode($row->conditions);
        // It is the number of days for new_user_only, and does nothing alone.
        unset($conditions['new_user_max_days']);

        return (int) $row->type === self::TO_THE_BALANCE
            && array_keys($rewards) === ['balance']
            && (int) $rewards['balance'] % 100 === 0
            && array_filter($conditions) === []
            && array_filter(self::decode($row->limits)) === []
            && (float) (self::decode($row->special_config)['festival_bonus'] ?? 1) <= 1
            && (int) $row->max_usage - (int) $row->usage_count === 1;
    }
}
