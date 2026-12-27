<?php

declare(strict_types=1);

namespace App\Services\Import;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use stdClass;
use function array_diff_key;
use function array_intersect_key;
use function array_map;
use function array_values;
use function date;
use function explode;
use function in_array;
use function intdiv;
use function min;
use function mktime;
use function str_starts_with;
use function strtolower;
use function strtotime;
use function trim;

/**
 * A site that runs V2Board 1.7.4 or the wyx2685 fork of it.
 */
final class V2board extends V2boardFamily
{
    private const PRICES = [
        'month_price',
        'quarter_price',
        'half_year_price',
        'year_price',
        'two_year_price',
        'three_year_price',
        'onetime_price',
        'reset_price',
    ];
    private const SUBSCRIBE_PATH = '/api/v1/client/subscribe';
    private const SING_BOX = 'sing-box.json';
    private const OTHER_TEMPLATES = [self::SING_BOX => 'sing-box', 'sing-box.old.json' => '旧版 sing-box'];
    // The show_subscribe_method that put something else than the token of the user in the link.
    private const PASSING_LINKS = [1, 2];

    /**
     * @var array<int, int> plan id => how its traffic starts over
     */
    private array $reset_methods;

    public function subscribePath(): string
    {
        $path = trim((string) ($this->config['subscribe_path'] ?? ''));

        return $path === '' ? self::SUBSCRIBE_PATH : $path;
    }

    public function giftCards(): array
    {
        $cards = [];

        foreach ($this->giftCardRows() as $row) {
            if ($this->isPlainGiftCard($row)) {
                $cards[] = new OldGiftCard(strtolower(trim($row->code)), intdiv((int) $row->value, 100), (int) $row->created_at);
            }
        }

        return $cards;
    }

    public function templates(): OldTemplates
    {
        $sing_box = SingBoxTemplate::read($this->templates[self::SING_BOX] ?? '', static fn (array $group): array => match (true) {
            $group['type'] === 'selector' && ($group['tag'] === '节点选择' || str_starts_with($group['tag'], '#')),
            $group['type'] === 'urltest' && $group['tag'] === '自动选择' => ['{nodes}'],
            default => [],
        });
        $others = array_intersect_key(self::OTHER_TEMPLATES, $this->templates);

        return new OldTemplates(
            $this->templates['clash.yaml'] ?? null,
            $this->templates['surge.conf'] ?? null,
            $this->templates['surfboard.conf'] ?? null,
            $this->templates['stash.yaml'] ?? null,
            $sing_box,
            array_values($sing_box === null ? $others : array_diff_key($others, [self::SING_BOX => 0]))
        );
    }

    public function warnings(): array
    {
        return in_array((int) ($this->config['show_subscribe_method'] ?? 0), self::PASSING_LINKS, true)
            ? [
                '旧站给用户的订阅地址是一次性或限时的（show_subscribe_method），里面没有真的令牌，搬过来以后全部失效，用户要到新站重新复制',
                ...parent::warnings(),
            ]
            : parent::warnings();
    }

    protected function defaults(): array
    {
        // It has no switch for the reminders and always sends them.
        return ['app_name' => 'V2Board', 'reset_traffic_method' => self::FIRST_OF_MONTH, 'remind_mail_enable' => 1];
    }

    protected function nodeRows(): V2boardNodes
    {
        return V2boardNodes::of($this->db);
    }

    protected function prices(stdClass $plan): array
    {
        $prices = [];

        foreach (self::PRICES as $name) {
            if ($plan->{$name} !== null) {
                $prices[$name] = self::yuan((int) $plan->{$name});
            }
        }

        return $prices;
    }

    /**
     * It looks every midnight whether it is the day.
     */
    protected function nextReset(stdClass $user, int $expires_at): ?int
    {
        $this->reset_methods ??= $this->db->table('v2_plan')->get()->keyBy('id')->map($this->resetMethod(...))->all();
        [$year, $month, $day] = array_map(intval(...), explode('-', date('Y-n-j', $this->now)));

        return match ($this->reset_methods[$user->plan_id] ?? null) {
            self::FIRST_OF_MONTH => (int) mktime(0, 0, 0, $month + 1, 1, $year),
            self::DAY_OF_EXPIRY => self::nextOfDay((int) date('j', $expires_at), $year, $month, $day),
            self::FIRST_OF_YEAR => (int) mktime(0, 0, 0, 1, 1, $year + 1),
            self::DATE_OF_EXPIRY => self::nextOfDate($expires_at, $this->now),
            default => null,
        };
    }

    protected function rewarded(): array
    {
        // Only the fork goes on with an order that a later one has replaced.
        return $this->db->getSchemaBuilder()->hasTable('v2_giftcard') ? [self::OPENED, self::REPLACED] : [self::OPENED];
    }

    protected function otherGiftCards(): int
    {
        return $this->giftCardRows()->reject(fn (stdClass $row): bool => $this->isPlainGiftCard($row))->count();
    }

    /**
     * @return Collection<int, stdClass>
     */
    private function giftCardRows(): Collection
    {
        return $this->db->getSchemaBuilder()->hasTable('v2_giftcard')
            ? $this->db->table('v2_giftcard')->where('ended_at', '>', $this->now)
                ->where(static function (Builder $query): void {
                    $query->whereNull('limit_use')->orWhere('limit_use', '>', 0);
                })
                ->get()
            : new Collection();
    }

    private function isPlainGiftCard(stdClass $row): bool
    {
        return (int) $row->type === 1 && (int) $row->limit_use === 1 && (int) $row->value % 100 === 0
            && (int) $row->started_at <= $this->now;
    }

    /**
     * The last day of a month that is too short stands in for the day.
     */
    private static function nextOfDay(int $wanted, int $year, int $month, int $day): int
    {
        $in = static fn (int $month): int => min($wanted, (int) date('t', (int) mktime(0, 0, 0, $month, 1, $year)));

        return $in($month) > $day
            ? (int) mktime(0, 0, 0, $month, $in($month), $year)
            : (int) mktime(0, 0, 0, $month + 1, $in($month + 1), $year);
    }

    private static function nextOfDate(int $expires_at, int $now): int
    {
        $wanted = date('m-d', $expires_at);
        $year = (int) date('Y', $now);

        return (int) strtotime(($wanted > date('m-d', $now) ? $year : $year + 1) . '-' . $wanted);
    }
}
