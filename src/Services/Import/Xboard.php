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
use function implode;
use function in_array;
use function intdiv;
use function md5;
use function sprintf;
use function str_replace;
use function strtolower;
use function strtr;
use function trim;
use const ARRAY_FILTER_USE_BOTH;

/**
 * A site that runs Xboard, which keeps its settings in the database and all nodes in one table.
 */
final class Xboard extends V2boardFamily
{
    private const NO_LIMIT = '不限制';
    private const EXPIRED = 2;
    private const DISABLED = 3;
    private const TO_THE_BALANCE = 1;
    private const OTHER_TEMPLATES = ['clash' => '旧内核的 Clash', 'singbox' => 'sing-box'];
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
        $sing_box = SingBoxTemplate::read($own['singbox'] ?? '', self::nodesOf(...));
        $others = array_filter(
            $own,
            static fn (?string $template, string $name): bool => $template !== $clash && ($name !== 'singbox' || $sing_box === null),
            ARRAY_FILTER_USE_BOTH
        );

        return new OldTemplates(
            $clash,
            $own['surge'] ?? null,
            $own['surfboard'] ?? null,
            // Here Stash gets the one for Clash anyway.
            ($own['stash'] ?? null) === $clash ? null : $own['stash'] ?? null,
            $sing_box,
            array_values(array_intersect_key(self::OTHER_TEMPLATES, $others))
        );
    }

    public function leftBehind(): array
    {
        return array_filter([
            ...parent::leftBehind(),
            '按时段变的节点倍率（时段是上海时间，新站的时区不同，一直用平时的那个；要用请在后台节点页自己填）' => XboardNodes::hasSameClock($this->now)
                ? 0
                : $this->db->table('v2_server')->where('rate_time_enable', true)->count(),
            '启用着的插件（不算支付）' => $this->db->table('v2_plugins')->where('is_enabled', true)->where('type', 'feature')->count(),
        ]);
    }

    public function warnings(): array
    {
        $warnings = parent::warnings();
        $off = $this->db->table('v2_server')->where('enabled', false);
        $still_used = (clone $off)->whereNull('machine_id')->pluck('name')->all();
        $by_machine = $off->whereNotNull('machine_id')->pluck('name')->all();

        if ($by_machine !== []) {
            $warnings[] = '这些节点在旧站停用了，新站也是停用。要恢复，除了在后台改状态，还要用 php xcat NodeCredential 把它加回那台机器：'
                . implode('、', $by_machine);
        }

        if ($still_used !== []) {
            $warnings[] = '旧站的「停用」只管按机器连的后端，这些节点停用了也一直有人能用，照旧带过来了，要停请在后台节点页把状态改成「停用」：'
                . implode('、', $still_used);
        }

        foreach (XboardNodes::hasSameClock($this->now) ? XboardNodes::deadRanges($this->db) : [] as $name => $ranges) {
            $warnings[] = '节点 ' . $name . ' 的倍率时段 ' . $ranges . ' 起点晚于终点，在旧站从来没有生效过，没有带过来。要跨零点的，请在后台节点页拆成两段填';
        }

        return $warnings;
    }

    protected function defaults(): array
    {
        return ['app_name' => 'XBoard', 'reset_traffic_method' => self::DAY_OF_EXPIRY, 'subscribe_path' => 's', 'remind_mail_enable' => 0];
    }

    protected function nodeRows(): V2boardNodes
    {
        return XboardNodes::of($this->db, $this->now);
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
     * @param array<string, mixed> $group
     *
     * @return list<string>|null
     */
    private static function nodesOf(array $group): ?array
    {
        return isset($group['fallback']) ? null : SingBoxTemplate::matching((string) ($group['include'] ?? ''), (string) ($group['exclude'] ?? ''));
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
