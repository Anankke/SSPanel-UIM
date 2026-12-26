<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Config;
use App\Models\Node;
use App\Models\User;
use App\Services\Subscribe\SurgeProfile;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\Utils;
use function array_chunk;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_keys;
use function base64_decode;
use function base64_encode;
use function bcadd;
use function count;
use function date;
use function in_array;
use function is_string;
use function preg_match;
use function sprintf;
use function str_contains;
use function strlen;
use function strtotime;
use function substr;
use function usort;

/**
 * Asks the old site and the new one the same, as back ends and as clients, and compares the accounts.
 */
final class SiteComparison
{
    private const USERS_AT_ONCE = 8;
    private const SUBSCRIPTIONS = [
        SiteAnswers::CLASH => '订阅',
        SiteAnswers::SURGE => ' Surge 订阅',
        SiteAnswers::SURFBOARD => ' Surfboard 订阅',
        SiteAnswers::QUANTUMULT_X => ' Quantumult X 订阅',
    ];
    // Of these only Clash has all.
    private const TRANSPORTS_IN_LINES = ['', 'tcp', 'ws'];

    private readonly Comparison $result;

    /**
     * @var list<OldNode>
     */
    private readonly array $nodes;

    /**
     * @var array<string, OldNode>
     */
    private readonly array $nodes_by_name;

    /**
     * @var array<string, string> name of a node that was not brought over => why
     */
    private readonly array $lost;

    /**
     * @var array<int, OldUser> by id
     */
    private readonly array $users;

    /**
     * What the new site tells a Shadowsocks 2022 node about its users.
     *
     * @var array<string, array<int, string>> key of the node => user id => credential
     */
    private array $credentials = [];

    private function __construct(
        private readonly OldSite $site,
        private readonly SiteAnswers $old,
        private readonly SiteAnswers $new,
        private readonly int $now,
    ) {
        $this->result = new Comparison();
        $this->nodes = $site->nodes();
        $nodes_by_name = [];

        foreach ($this->nodes as $node) {
            $nodes_by_name[$node->name] = $nodes_by_name[SurgeProfile::name($node->name)] = $node;
        }

        $this->nodes_by_name = $nodes_by_name;
        $this->lost = $site->lostNodes();
        $users = [];

        foreach ($site->users() as $user) {
            $users[$user->id] = $user;
        }

        $this->users = $users;
    }

    /**
     * @throws ImportRefused
     */
    public static function run(OldSite $site, SiteAnswers $old, SiteAnswers $new, int $now): Comparison
    {
        if (Config::obtain('enable_rate_limit') || Config::obtain('subscribe_log')) {
            throw new ImportRefused('比对时每个用户的订阅都会问一次。请先在后台关掉「站点设置」里的请求限制和「其他设置」里的订阅日志，比完再打开');
        }

        // Both may be behind one web server that goes by the Host, and that is the same for both here.
        if (! $new->isNew()) {
            throw new ImportRefused('新站地址上回答节点后端的不是新站。请换一个能直接连到新站的地址，比如 http://127.0.0.1:端口');
        }

        if ($old->isNew()) {
            throw new ImportRefused('旧站地址上回答节点后端的是新站。请换一个能直接连到旧站的地址');
        }

        $silent = Node::query()->where('node_heartbeat', 0)->pluck('id')->all();
        $comparison = new self($site, $old, $new, $now);

        try {
            $comparison->askAsBackEnds();
            $comparison->askAsClients();
        } finally {
            // It was not their back end that asked: the administrator watches here which ones have come over.
            Node::query()->whereIn('id', $silent)->update(['node_heartbeat' => 0]);
        }

        $comparison->compareAccounts();

        return $comparison->result;
    }

    /**
     * @throws ImportRefused
     */
    private function askAsBackEnds(): void
    {
        foreach ($this->nodes as $node) {
            // A relay has no back end.
            if ($node->parent_id !== null) {
                continue;
            }

            $whose = '节点 ' . $node->name . '（' . $node->key() . '）';

            foreach ([$node->key(), ...$node->also_asked_as] as $index => $asked_as) {
                $so_asked = $index === 0 ? $whose : $whose . '用编号 ' . $asked_as . ' 问';
                $before = $this->old->listener($node, $asked_as);
                $after = $this->new->listener($node, $asked_as);

                if ($this->bothAnswered($so_asked . '的配置', $before, $after)) {
                    $this->result->compare('节点配置', $so_asked, ListenerFacts::of($node, $before), ListenerFacts::of($node, $after));
                }
            }

            $before = $this->old->users($node);
            $after = $this->new->users($node);

            if ($this->bothAnswered($whose . '的用户', $before, $after)) {
                $this->compareUsers($node, $whose, self::byUser($before), self::byUser($after));
            }
        }
    }

    /**
     * @param array<int, array<string, int|string>> $before
     * @param array<int, array<string, int|string>> $after
     */
    private function compareUsers(OldNode $node, string $whose, array $before, array $after): void
    {
        $is_ss2022 = ProxyFacts::isSs2022(['cipher' => $node->custom_config['method'] ?? '']);

        foreach (array_keys($before + $after) as $id) {
            $user = '用户 ' . $id . '（' . (isset($this->users[$id]) ? $this->users[$id]->email : '旧库里没有') . '）';

            if (! isset($after[$id]) && $node->traffic_limit > 0 && $node->traffic_used >= $node->traffic_limit) {
                $this->result->expect('流量用完的节点：旧站只从订阅里拿掉，新站连后端也不给用户');
            } elseif (! isset($after[$id])) {
                $this->result->differences[] = $whose . '：旧站给了' . $user . '，新站没给';
            } elseif (! isset($before[$id])) {
                if (isset($this->users[$id]) && $this->users[$id]->is_admin) {
                    $this->result->expect('管理员能用所有节点');
                } else {
                    $this->result->differences[] = $whose . '：新站给了' . $user . '，旧站没给';
                }
            } else {
                if ($is_ss2022) {
                    $this->credentials[$node->key()][$id] = (string) $after[$id]['凭据'];
                    unset($before[$id]['凭据'], $after[$id]['凭据']);
                    $this->result->expect('Shadowsocks 2022 的用户密钥（节点）');
                }

                $this->result->compare('节点上的用户', $whose . '的' . $user, $before[$id], $after[$id]);
            }
        }
    }

    private function askAsClients(): void
    {
        // Those whom the old site gives a subscription.
        $users = array_filter($this->users, fn (OldUser $user): bool => ! $user->is_banned && $user->traffic > 0
            && ($user->expires_at === null || $user->expires_at > $this->now));

        foreach (array_chunk($users, self::USERS_AT_ONCE) as $some) {
            foreach (array_keys(self::SUBSCRIPTIONS) as $flag) {
                $this->askForSome($some, $flag);
            }
        }
    }

    /**
     * @param list<OldUser> $users
     */
    private function askForSome(array $users, string $flag): void
    {
        $path = $this->site->subscribePath();
        $answers = [];

        foreach ($users as $index => $user) {
            $answers[$index . ' old'] = $this->old->subscription($path, $user->subscribe_token, $flag);
            $answers[$index . ' new'] = $this->new->subscription($path, $user->subscribe_token, $flag);
        }

        try {
            $answers = Utils::unwrap($answers);
        } catch (GuzzleException $e) {
            throw new ImportRefused('问订阅时断了：' . $e->getMessage());
        }

        foreach ($users as $index => $user) {
            $whose = '用户 ' . $user->id . '（' . $user->email . '）的' . self::SUBSCRIPTIONS[$flag];
            $before = $answers[$index . ' old'];
            $after = $answers[$index . ' new'];

            if ($this->bothAnswered($whose, $before, $after)) {
                $this->compareProxies($user, $flag, $whose, $before, $after);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     */
    private function compareProxies(OldUser $user, string $flag, string $whose, array $before, array $after): void
    {
        $before = self::byName($before);
        $after = self::byName($after);

        foreach (array_keys($before + $after) as $name) {
            $name = (string) $name;
            $node = $this->nodes_by_name[$name] ?? null;
            $olds = $before[$name] ?? [];
            $news = $after[$name] ?? [];

            if ($node === null && isset($this->lost[$name])) {
                $this->result->expect('没有带过来的节点');
                continue;
            }

            // What show_info_to_server_enable puts in front of the nodes
            if ($node === null && preg_match('/^(剩余流量|套餐到期|距离下次重置剩余)：/u', $name) === 1) {
                continue;
            }

            foreach (array_keys($olds + $news) as $i) {
                if (isset($olds[$i], $news[$i]) && self::lacksServerKey($olds[$i])) {
                    $this->result->expect('旧站的' . self::SUBSCRIPTIONS[$flag] . '没写 Shadowsocks 2022 的服务端密钥，本来就连不上');
                } elseif (isset($olds[$i], $news[$i])) {
                    $this->compareProxy($user, $node, $whose . '里的节点 ' . $name, $olds[$i], $news[$i]);
                } elseif (isset($olds[$i]) && $flag !== SiteAnswers::CLASH && $node !== null && self::isBeyondLines($node)) {
                    $this->result->expect('旧站的' . self::SUBSCRIPTIONS[$flag] . '把节点的传输方式漏掉了，本来就连不上，新站不给');
                } elseif (isset($olds[$i])) {
                    $this->result->differences[] = $whose . '：旧站有节点 ' . $name . '，新站没有';
                } elseif ($user->is_admin) {
                    $this->result->expect('管理员能用所有节点');
                } elseif ($flag !== SiteAnswers::CLASH) {
                    $this->result->expect('新站的' . self::SUBSCRIPTIONS[$flag] . '多给了旧站写不出的节点');
                } else {
                    $this->result->differences[] = $whose . '：新站有节点 ' . $name . '，旧站没有';
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function compareProxy(OldUser $user, ?OldNode $node, string $whose, array $before, array $after): void
    {
        $old = ProxyFacts::of($before);
        $new = ProxyFacts::of($after);

        if ($node !== null && ProxyFacts::isSs2022($before) && ProxyFacts::isSs2022($after)) {
            $this->result->expect('Shadowsocks 2022 的用户密钥（订阅）');
            $landing = $node->protocol . ':' . ($node->parent_id ?? $node->id);
            $credential = $this->credentials[$landing][$user->id] ?? null;
            $key = (string) $new['凭据'];

            if ($credential !== null && $key !== base64_encode(substr($credential, 0, strlen((string) base64_decode($key, true))))) {
                $this->result->differences[] = $whose . '：新站给客户端的用户密钥，和它给节点的不是一把';
            }

            unset($old['凭据'], $new['凭据']);
        }

        if (preg_match('/^(\d+)-(\d+)$/', $node->port ?? '', $range) === 1 && $old['端口'] !== $new['端口']
            && $old['端口'] >= (int) $range[1] && $old['端口'] <= (int) $range[2] && $new['端口'] === (int) $range[1]
        ) {
            $this->result->expect('端口是一段的节点：旧站每次随便给一个，新站都给第一个');
            unset($old['端口'], $new['端口']);
        }

        if (isset($before['smux'])) {
            $this->result->expect('旧站的 Clash 订阅开了多路复用，新站不开，照样能连');
        }

        if (($new['TLS 指纹'] ?? '') === 'random' && ($old['TLS 指纹'] ?? '') !== '') {
            $this->result->expect('TLS 指纹是随机的节点：旧站每次随便挑一种，新站让客户端自己挑');
            unset($old['TLS 指纹'], $new['TLS 指纹']);
        }

        if ($old['传输'] === 'http' && $old['Host'] === '' && $new['Host'] !== '') {
            $this->result->expect('V2Board 1.7.4 的 Clash 订阅没写 HTTP 伪装的 Host，新站写了');
            unset($old['Host'], $new['Host']);
        }

        if (($node?->custom_config['network'] ?? '') === 'httpupgrade' && $old['传输'] === 'tcp') {
            $this->result->expect('旧站的订阅写不出 httpupgrade');
            $transport = array_flip(['传输', '路径', 'Host']);
            [$old, $new] = [array_diff_key($old, $transport), array_diff_key($new, $transport)];
        }

        $this->result->compare('订阅里的节点', $whose, $old, $new);
    }

    private function compareAccounts(): void
    {
        $new_users = User::query()->get(['id', 'email', 'money', 'commission', 'class', 'class_expire'])->keyBy('id')->all();
        $old = ['人数' => count($this->users), '余额合计' => '0', '佣金合计' => '0'];
        $new_site = ['人数' => count($new_users), '余额合计' => '0', '佣金合计' => '0'];

        foreach ($new_users as $user) {
            $new_site['余额合计'] = bcadd($new_site['余额合计'], sprintf('%.2F', $user->money), 2);
            $new_site['佣金合计'] = bcadd($new_site['佣金合计'], $user->commission, 2);
        }

        foreach ($this->users as $user) {
            $old['余额合计'] = bcadd($old['余额合计'], $user->balance, 2);
            $old['佣金合计'] = bcadd($old['佣金合计'], $user->commission, 2);
            $new = $new_users[$user->id] ?? null;
            $whose = '用户 ' . $user->id . '（' . $user->email . '）';

            if ($new === null) {
                $this->result->differences[] = $whose . '：新站没有';
                continue;
            }

            $expires_at = (int) strtotime((string) $new->class_expire);
            $this->result->compare('账号', $whose, [
                '等级有效' => $user->group_id !== null && ($user->expires_at === null || $user->expires_at > $this->now),
                '到期' => $user->expires_at === null ? People::NEVER : date('Y-m-d H:i:s', $user->expires_at),
                '余额' => $user->balance,
                '佣金' => $user->commission,
            ], [
                '等级有效' => $new->class > 0 && $expires_at > $this->now,
                '到期' => date('Y-m-d H:i:s', $expires_at),
                '余额' => sprintf('%.2F', $new->money),
                '佣金' => $new->commission,
            ]);
        }

        $this->result->compare('合计', '全站', $old, $new_site);
    }

    /**
     * V2Board 1.7.4 gives Quantumult X the UUID of the user instead.
     *
     * @param array<string, mixed> $proxy
     */
    private static function lacksServerKey(array $proxy): bool
    {
        return ProxyFacts::isSs2022($proxy) && ! str_contains((string) $proxy['password'], ':');
    }

    /**
     * Whether clients that take the nodes in lines cannot connect to it.
     */
    private static function isBeyondLines(OldNode $node): bool
    {
        return ! in_array($node->custom_config['network'] ?? '', self::TRANSPORTS_IN_LINES, true)
            || isset($node->custom_config['header']['type'])
            || isset($node->custom_config['vless_encryption']);
    }

    /**
     * @phpstan-assert-if-true !string $before
     * @phpstan-assert-if-true !string $after
     */
    private function bothAnswered(string $what, mixed $before, mixed $after): bool
    {
        foreach ([$this->old->name => $before, $this->new->name => $after] as $name => $answer) {
            if (is_string($answer)) {
                $this->result->differences[] = $what . '：' . $name . '没有给出来（' . $answer . '）';
            }
        }

        return ! is_string($before) && ! is_string($after);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, array<string, int|string>>
     */
    private static function byUser(array $rows): array
    {
        $users = [];

        foreach ($rows as $row) {
            // The new site gives a user 0 when there is none, as back ends take an empty list for no change.
            if ((int) $row['id'] !== 0) {
                $users[(int) $row['id']] = [
                    '凭据' => (string) $row['uuid'],
                    '限速' => (int) ($row['speed_limit'] ?? 0),
                    '设备数上限' => (int) ($row['device_limit'] ?? 0),
                ];
            }
        }

        return $users;
    }

    /**
     * @param list<array<string, mixed>> $proxies
     *
     * @return array<int|string, list<array<string, mixed>>>
     */
    private static function byName(array $proxies): array
    {
        $names = [];
        usort($proxies, static fn (array $a, array $b): int => [$a['server'], $a['port']] <=> [$b['server'], $b['port']]);

        foreach ($proxies as $proxy) {
            $names[(string) $proxy['name']][] = $proxy;
        }

        return $names;
    }
}
