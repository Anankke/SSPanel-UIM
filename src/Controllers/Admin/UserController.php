<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\User;
use App\Services\Account\SignUp;
use App\Services\AccountStanding;
use App\Services\AccountStandingRefused;
use App\Services\DB;
use App\Services\Entitlement;
use App\Services\I18n;
use App\Services\Password;
use App\Services\Purse;
use App\Services\Wallet;
use App\Utils\DataTable;
use App\Utils\Tools;
use DateTimeImmutable;
use Exception;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_keys;
use function bccomp;
use function bcround;
use function is_finite;
use function is_numeric;
use function ltrim;
use function sprintf;
use function str_replace;
use function strtolower;
use function trim;

final class UserController extends BaseController
{
    private const array NUMBERS = [
        'ref_by' => ['邀请人', 0, 4294967295],
        'discount' => ['个人折扣', 0, 100],
        'commission_rate' => ['返利比例', 0, 100.0],
        'commission_type' => ['返几次', 0, 2],
        'port' => ['SS 端口', 0, 4294967295],
        'node_group' => ['节点群组', 0, 65535],
        'class' => ['账户等级', -32768, 32767],
        'auto_reset_day' => ['免费用户流量重置日', 0, 65535],
        'auto_reset_bandwidth' => ['重置的免费流量', 0, 9999999999.99],
        'node_speedlimit' => ['速度限制', 0, 4294967295],
        'node_iplimit' => ['同时连接 IP 限制', 0, 65535],
    ];

    private static array $details = [
        'field' => [
            'op' => '操作',
            'id' => '用户ID',
            'user_name' => '昵称',
            'email' => '邮箱',
            'money' => '余额',
            'ref_by' => '邀请人',
            'transfer_enable' => '流量限制',
            'transfer_used' => '当期用量',
            'class' => '等级',
            'is_admin' => '是否管理员',
            'is_banned' => '是否封禁',
            'is_inactive' => '是否闲置',
            'reg_date' => '注册时间',
            'class_expire' => '等级过期',
        ],
        'create_dialog' => [
            [
                'id' => 'email',
                'info' => '登录邮箱',
                'type' => 'input',
                'placeholder' => '',
            ],
            [
                'id' => 'password',
                'info' => '登录密码',
                'type' => 'input',
                'placeholder' => '留空则随机生成',
            ],
            [
                'id' => 'ref_by',
                'info' => '邀请人',
                'type' => 'input',
                'placeholder' => '邀请人的用户id，可留空',
            ],
            [
                'id' => 'balance',
                'info' => '账户余额',
                'type' => 'input',
                'placeholder' => '-1为按默认设置，其他为指定值',
            ],
        ],
    ];

    private static array $update_field = [
        'email',
        'user_name',
        'pass',
        'money_adjust',
        'money_remark',
        'commission_adjust',
        'commission_remark',
        'ref_by',
        'discount',
        'commission_rate',
        'commission_type',
        'port',
        'method',
        'transfer_enable',
        'node_group',
        'class',
        'class_expire',
        'auto_reset_day',
        'auto_reset_bandwidth',
        'node_speedlimit',
        'node_iplimit',
        'locale',
        'banned_reason',
        'remark',
    ];

    private static array $list_columns = [
        'id',
        'user_name',
        'email',
        'money',
        'ref_by',
        'transfer_enable',
        'u',
        'd',
        'class',
        'is_admin',
        'account_standing',
        'is_inactive',
        'reg_date',
        'class_expire',
    ];

    private static array $columns = [
        'email',
        'user_name',
        'ref_by',
        'discount',
        'commission_rate',
        'commission_type',
        'port',
        'method',
        'locale',
        'is_admin',
        'remark',
    ];

    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->fetch('admin/user/index.tpl')
        );
    }

    /**
     * @throws Exception
     */
    public function create(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $email = strtolower(trim($request->getParam('email')));
        $ref_by = $request->getParam('ref_by');
        $password = $request->getParam('password');
        $balance = $request->getParam('balance');

        if ($email === '') {
            return $response->withJson([
                'ret' => 0,
                'msg' => '邮箱不能为空',
            ]);
        }

        $exist = (new User())->where('email', $email)->first();

        if ($exist !== null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '邮箱已存在',
            ]);
        }

        $problem = Tools::numberProblem(['ref_by' => $ref_by ?: 0, 'balance' => $balance ?: 0], [
            'ref_by' => self::NUMBERS['ref_by'],
            'balance' => ['账户余额', -1, 9999999999.99],
        ]);

        if ($problem !== null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $problem,
            ]);
        }

        if ($password === '') {
            $password = Tools::genRandomChar(16);
        }

        $user = SignUp::make('user', $email, $password, (int) $ref_by);
        $user->money = $balance > 0 ? $balance : 0;
        $user->save();

        return $response->withJson([
            'ret' => 1,
            'msg' => '添加成功，用户邮箱：' . $email . ' 密码：'.$password,
        ]);
    }

    /**
     * @throws Exception
     */
    public function edit(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = (new User())->find($args['id']);

        if ($user === null) {
            return $response->withRedirect('/admin/user');
        }

        $user->last_use_time = Tools::toDateTime($user->last_use_time);
        $user->last_check_in_time = Tools::toDateTime($user->last_check_in_time);
        $user->last_login_time = Tools::toDateTime($user->last_login_time);

        return $response->write(
            $this->view()
                ->assign('update_field', self::$update_field)
                ->assign('edit_user', $user)
                ->assign('mfa_enabled', $user->checkMfaStatus()['require'])
                ->assign('ss_methods', Tools::getSsMethod())
                ->assign('locales', I18n::getLocaleList())
                ->fetch('admin/user/edit.tpl')
        );
    }

    public function update(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];
        $user = (new User())->findOrFail($id);
        $form = (array) $request->getParsedBody();
        $problem = Tools::numberProblem($form, self::NUMBERS);

        if (isset($form['class_expire'])) {
            $form['class_expire'] = self::readTime(self::input($request, 'class_expire'));
            $problem ??= $form['class_expire'] === null ? '等级过期时间要写成 2026-12-31 23:59:59 这样' : null;
        }

        if (isset($form['transfer_enable']) && Tools::autoBytesR(self::input($request, 'transfer_enable')) < 0) {
            $problem ??= '流量限制要写成数字加单位，比如 100GB';
        }

        if (isset($form['email']) &&
            User::query()->where('email', strtolower(trim(self::input($request, 'email'))))->where('id', '!=', $id)->exists()
        ) {
            $problem ??= '邮箱已存在';
        }

        if ($problem !== null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $problem,
            ]);
        }

        $deltas = [];

        foreach (Purse::cases() as $purse) {
            $adjust = $request->getParam($purse->value . '_adjust') ?? '';

            if ($adjust === '') {
                continue;
            }

            if (! is_numeric($adjust) || ! is_finite((float) $adjust)) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => Purse::LABELS[$purse->value] . '调整额格式错误',
                ]);
            }

            $deltas[$purse->value] = bcround(sprintf('%.10F', (float) $adjust), 2);
        }

        try {
            self::changeStanding($id, $request);
        } catch (AccountStandingRefused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        $label = '';

        try {
            DB::connection()->transaction(static function () use ($id, $request, $deltas, &$label): void {
                foreach ($deltas as $purse => $delta) {
                    $label = Purse::LABELS[$purse];
                    self::adjust($id, Purse::from($purse), $delta, (string) $request->getParam($purse . '_remark'));
                }
            });
        } catch (LogicException) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $label . '不足，无法扣除',
            ]);
        }

        if ($request->getParam('pass') !== '' && $request->getParam('pass') !== null) {
            Password::change($user, $request->getParam('pass'));
        }

        // 页面只提交改过的字段，没提交的不写，打开页面以后付款、上报流量、封禁改过的值才不会被盖掉
        foreach (self::$columns as $column) {
            $value = $request->getParam($column);

            if ($value === null) {
                continue;
            }

            $user->$column = match ($column) {
                'email' => strtolower(trim($value)),
                'is_admin' => $value === 'true' ? 1 : 0,
                default => $value,
            };
        }

        Entitlement::set($user, $form);

        if (! $user->save()) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '修改失败',
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '修改成功',
        ]);
    }

    public function disableMfa(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        (new User())->findOrFail((int) $args['id'])->disableMfa();

        return $response->withJson([
            'ret' => 1,
            'msg' => '已关闭两步验证',
        ]);
    }

    public function delete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $id = $args['id'];
        $user = (new User())->findOrFail((int) $id);

        if (! $user->kill()) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '删除失败',
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '删除成功',
        ]);
    }

    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $length = $request->getParam('length');
        $page = $request->getParam('start') / $length + 1;
        $draw = $request->getParam('draw');

        $query = User::query();

        DataTable::applySearch($query, $request, ['id', 'ref_by'], ['user_name', 'email', 'im_value'], [
            'is_admin' => ['否', '是'],
            'account_standing' => ['active' => '否', 'banned_manual' => '是', 'banned_detect' => '是'],
            'is_inactive' => ['否', '是'],
        ]);

        DataTable::applyOrder(
            $query,
            $request,
            str_replace('is_banned', 'account_standing', array_keys(self::$details['field'])),
            [
                'id',
                'user_name',
                'email',
                'money',
                'ref_by',
                'class',
                'is_admin',
                'account_standing',
                'is_inactive',
                'reg_date',
                'class_expire',
            ],
            'id'
        );

        $total = (new User())->count();
        $users = $query->paginate($length, self::$list_columns, '', $page);

        foreach ($users as $user) {
            $user->op = '<button class="btn btn-red" id="delete-user-' . $user->id . '" 
            onclick="deleteUser(' . $user->id . ')">删除</button>
            <a class="btn btn-primary" href="/admin/user/' . $user->id . '/edit">编辑</a>';
            $user->transfer_enable = $user->enableTraffic();
            $user->transfer_used = $user->usedTraffic();
            $user->is_admin = $user->is_admin === 1 ? '是' : '否';
            $user->is_banned = $user->isBanned() ? '是' : '否';
            $user->is_inactive = $user->is_inactive === 1 ? '是' : '否';
        }

        return $response->withJson([
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $users->total(),
            'users' => $users,
        ]);
    }

    /**
     * The time of day may be left out. Returns null for what is not a date.
     */
    private static function readTime(string $text): ?string
    {
        foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d'] as $format) {
            $time = DateTimeImmutable::createFromFormat($format, str_replace('/', '-', trim($text)));

            // A year of two digits is read as one of the first century.
            if ($time !== false && DateTimeImmutable::getLastErrors() === false && $time->format('Y') >= 1000) {
                return $time->format('Y-m-d H:i:s');
            }
        }

        return null;
    }

    private static function adjust(int $id, Purse $purse, string $delta, string $remark): void
    {
        $label = Purse::LABELS[$purse->value];
        $sign = bccomp($delta, '0', 2);

        if ($sign > 0) {
            Wallet::credit($id, $delta, $remark !== '' ? $remark : '管理员添加' . $label, $purse);
        } elseif ($sign < 0) {
            Wallet::debit($id, ltrim($delta, '-'), $remark !== '' ? $remark : '管理员扣除' . $label, $purse);
        }
    }

    /**
     * @throws AccountStandingRefused
     */
    private static function changeStanding(int $id, ServerRequest $request): void
    {
        $banned = $request->getParam('is_banned');
        $reason = $request->getParam('banned_reason');
        $shadow_banned = $request->getParam('is_shadow_banned');

        if ($banned === 'true') {
            AccountStanding::ban($id, $reason);
        } else {
            if ($reason !== null) {
                AccountStanding::setReason($id, $reason);
            }

            if ($banned !== null) {
                AccountStanding::unban($id);
            }
        }

        if ($shadow_banned !== null) {
            AccountStanding::setShadowBan($id, $shadow_banned === 'true');
        }
    }
}
